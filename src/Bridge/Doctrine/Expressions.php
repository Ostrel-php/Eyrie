<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\FieldMapping;
use Doctrine\ORM\Query\AST;
use Doctrine\ORM\Query\AST\Functions;
use Doctrine\ORM\Query\AST\Node;
use PhpParser\BuilderHelpers;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\VariadicPlaceholder;

/**
 * Converts the values and the conditions of DQL to the ones of a closure. A condition of SQL is true, false or unknown, and
 * keeps a row when it is true: the converted one is true for the same rows, `null` included.
 *
 * @internal
 */
final class Expressions
{
    private const array DATES = [
        Types::DATE_IMMUTABLE, Types::DATE_MUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIME_MUTABLE,
        Types::DATETIMETZ_IMMUTABLE, Types::DATETIMETZ_MUTABLE, 'date_point', 'day_point',
    ];

    private const array OPPOSITES = ['=' => '<>', '<>' => '=', '<' => '>=', '>=' => '<', '>' => '<=', '<=' => '>'];

    /**
     * @param array<string, Alias>                     $aliases  by name, with the ones of the queries around
     * @param \Closure(AST\Subselect, self): Statement $subquery
     * @param (\Closure(mixed): ?Expr)|null            $known    the nodes that have another meaning in the closure, such as an aggregate
     */
    public function __construct(
        public readonly Context $context,
        public readonly array $aliases,
        private readonly \Closure $subquery,
        public readonly ?\Closure $known = null,
    ) {
    }

    /** @param \Closure(mixed): ?Expr $known */
    public function knowing(\Closure $known): self
    {
        return new self($this->context, $this->aliases, $this->subquery, $known);
    }

    public function alias(string $name): Alias
    {
        return $this->aliases[$name] ?? throw new NotConvertible("the alias \"$name\" is not found");
    }

    /** @return array<string, Alias> the aliases that a condition reads, with the ones read by its subqueries */
    public function read(mixed $node): array
    {
        if ($node instanceof AST\PathExpression) {
            return isset($this->aliases[$node->identificationVariable]) ? [$node->identificationVariable => $this->aliases[$node->identificationVariable]] : [];
        }
        if (\is_string($node)) {
            return isset($this->aliases[$node]) ? [$node => $this->aliases[$node]] : [];
        }
        if ($node instanceof AST\Literal || $node instanceof AST\InputParameter) {
            return [];
        }
        $read = [];
        // the cast also gives the private properties of an aggregate
        foreach (\is_array($node) || $node instanceof Node ? (array) $node : [] as $child) {
            $read += \is_array($child) || $child instanceof Node || \is_string($child) ? $this->read($child) : [];
        }

        return $read;
    }

    public static function aggregate(mixed $node): ?AST\AggregateExpression
    {
        if ($node instanceof AST\AggregateExpression) {
            return $node;
        }
        if ($node instanceof Functions\CountFunction || $node instanceof Functions\SumFunction || $node instanceof Functions\AvgFunction || $node instanceof Functions\MinFunction || $node instanceof Functions\MaxFunction) {
            $aggregate = new \ReflectionProperty($node, 'aggregateExpression')->getValue($node);

            return $aggregate instanceof AST\AggregateExpression ? $aggregate : null;
        }

        return null;
    }

    /** The single node held by the nodes that only group others. */
    public static function unwrap(mixed $node): mixed
    {
        while (true) {
            $inner = match (true) {
                $node instanceof AST\ArithmeticExpression => $node->simpleArithmeticExpression ?? $node->subselect,
                $node instanceof AST\SimpleArithmeticExpression && 1 === \count($node->arithmeticTerms) => $node->arithmeticTerms[0],
                $node instanceof AST\ArithmeticTerm && 1 === \count($node->arithmeticFactors) => $node->arithmeticFactors[0],
                $node instanceof AST\ArithmeticFactor && null === $node->sign => $node->arithmeticPrimary,
                $node instanceof AST\ParenthesisExpression => $node->expression,
                $node instanceof AST\ConditionalPrimary => $node->simpleConditionalExpression ?? $node->conditionalExpression,
                $node instanceof AST\ConditionalFactor && !$node->not => $node->conditionalPrimary,
                $node instanceof AST\ConditionalTerm && 1 === \count($node->conditionalFactors) => $node->conditionalFactors[0],
                $node instanceof AST\ConditionalExpression && 1 === \count($node->conditionalTerms) => $node->conditionalTerms[0],
                default => $node,
            };
            if ($inner === $node) {
                return $node;
            }
            $node = $inner;
        }
    }

    /** Whether two parts of a query are written in the same way. */
    public static function isSame(mixed $a, mixed $b): bool
    {
        [$a, $b] = [self::unwrap($a), self::unwrap($b)];
        if ($a instanceof AST\PathExpression && $b instanceof AST\PathExpression) {
            return [$a->identificationVariable, $a->field] === [$b->identificationVariable, $b->field];
        }
        if ($a instanceof Node && $b instanceof Node) {
            return $a::class === $b::class && self::isSame((array) $a, (array) $b);
        }

        return \is_array($a) && \is_array($b) ? array_keys($a) === array_keys($b) && array_all($a, static fn (mixed $value, int|string $key) => self::isSame($value, $b[$key])) : $a === $b;
    }

    // Values

    public function value(mixed $node): Expr
    {
        $node = self::unwrap($node);
        if (null !== $known = null === $this->known ? null : ($this->known)($node)) {
            return $known;
        }

        return match (true) {
            $node instanceof AST\PathExpression => $this->path($node),
            $node instanceof AST\InputParameter => Context::copy($this->context->parameter($node->name)->value),
            $node instanceof AST\Literal => self::literal($node),
            $node instanceof AST\SimpleArithmeticExpression => $this->chain($node->arithmeticTerms, ['+' => BinaryOp\Plus::class, '-' => BinaryOp\Minus::class]),
            $node instanceof AST\ArithmeticTerm => $this->chain($node->arithmeticFactors, ['*' => BinaryOp\Mul::class, '/' => BinaryOp\Div::class]),
            $node instanceof AST\ArithmeticFactor => false === $node->sign ? new Expr\UnaryMinus($this->value($node->arithmeticPrimary)) : $this->value($node->arithmeticPrimary),
            $node instanceof AST\CoalesceExpression => $this->coalesce(array_values($node->scalarExpressions)),
            $node instanceof AST\NullIfExpression => new Expr\Ternary(new BinaryOp\Identical($this->value($node->firstExpression), $this->value($node->secondExpression)), self::null(), $this->value($node->firstExpression)),
            $node instanceof AST\GeneralCaseExpression, $node instanceof AST\SimpleCaseExpression => $this->cases($node),
            $node instanceof AST\Subselect => ($this->subquery)($node, $this)->value(),
            null !== self::aggregate($node) => throw new NotConvertible('an aggregate is used outside of a SELECT, HAVING or ORDER BY that Eyrie can group'),
            $node instanceof Functions\FunctionNode => $this->function($node),
            \is_string($node) => throw new NotConvertible("\"$node\" is not a value"),
            null === $node => self::null(),
            default => throw new NotConvertible('no equivalent for '.self::name($node)),
        };
    }

    private function path(AST\PathExpression $path): Expr
    {
        $alias = $this->alias($path->identificationVariable);

        return null === $path->field ? $alias->path() : $alias->read($path->field);
    }

    private static function literal(AST\Literal $literal): Expr
    {
        $value = $literal->value;

        return match ($literal->type) {
            AST\Literal::BOOLEAN => self::constant('true' === strtolower(\is_scalar($value) ? (string) $value : '') ? 'true' : 'false'),
            AST\Literal::NUMERIC => is_numeric($value) ? BuilderHelpers::normalizeValue($value + 0) : throw new NotConvertible('a number is not one'),
            default => \is_scalar($value) ? new Scalar\String_((string) $value) : self::null(),
        };
    }

    /**
     * @param array<mixed>                          $parts     the values, and their operators between them
     * @param array<string, class-string<BinaryOp>> $operators
     */
    private function chain(array $parts, array $operators): Expr
    {
        $value = null;
        $operator = null;
        foreach ($parts as $part) {
            if (\is_string($part) && isset($operators[$part])) {
                if (BinaryOp\Div::class === $operators[$part]) {
                    $this->context->note('a division of integers gives a float, as in PHP');
                }
                $operator = $operators[$part];
                continue;
            }
            $value = null === $value || null === $operator ? $this->value($part) : new $operator($value, $this->value($part));
        }

        return $value ?? throw new NotConvertible('an empty computation');
    }

    /** @param list<mixed> $nodes */
    private function coalesce(array $nodes): Expr
    {
        $value = $this->value(array_pop($nodes));
        foreach (array_reverse($nodes) as $node) {
            $value = new BinaryOp\Coalesce($this->value($node), $value);
        }

        return $value;
    }

    private function cases(AST\GeneralCaseExpression|AST\SimpleCaseExpression $node): Expr
    {
        $value = $this->value($node->elseScalarExpression);
        foreach (array_reverse($node instanceof AST\GeneralCaseExpression ? $node->whenClauses : $node->simpleWhenClauses) as $when) {
            $condition = match (true) {
                $when instanceof AST\WhenClause => $this->condition($when->caseConditionExpression),
                $when instanceof AST\SimpleWhenClause && $node instanceof AST\SimpleCaseExpression => $this->compare('=', $node->caseOperand, $when->caseScalarExpression),
                default => throw new NotConvertible('no equivalent for this CASE'),
            };
            $value = new Expr\Ternary($condition, $this->value($when->thenScalarExpression), $value);
        }

        return $value;
    }

    private function function(Functions\FunctionNode $node): Expr
    {
        return match (true) {
            $node instanceof Functions\LowerFunction => self::call('mb_strtolower', $this->value($node->stringPrimary)),
            $node instanceof Functions\UpperFunction => self::call('mb_strtoupper', $this->value($node->stringPrimary)),
            $node instanceof Functions\LengthFunction => self::call('mb_strlen', $this->value($node->stringPrimary)),
            $node instanceof Functions\AbsFunction => self::call('abs', $this->value($node->simpleArithmeticExpression)),
            $node instanceof Functions\SqrtFunction => self::call('sqrt', $this->value($node->simpleArithmeticExpression)),
            $node instanceof Functions\ModFunction => new BinaryOp\Mod($this->value($node->firstSimpleArithmeticExpression), $this->value($node->secondSimpleArithmeticExpression)),
            $node instanceof Functions\ConcatFunction => $this->concat($node->concatExpressions),
            $node instanceof Functions\SubstringFunction => $this->substring($node),
            $node instanceof Functions\TrimFunction => $this->trim($node),
            $node instanceof Functions\SizeFunction => self::call('count', $this->path($node->collectionPathExpression)),
            $node instanceof Functions\IdentityFunction => $this->identity($node),
            $node instanceof Functions\CurrentTimestampFunction => $this->now(null),
            $node instanceof Functions\CurrentDateFunction => $this->now('today'),
            // DATE_SUB is a DATE_ADD for the parser
            $node instanceof Functions\DateSubFunction => $this->move($node, '-'),
            $node instanceof Functions\DateAddFunction => $this->move($node, '+'),
            default => throw new NotConvertible('the DQL function '.strtoupper($node->name).'() has no equivalent: write a static method with #[SqlFunction]'),
        };
    }

    /** @param list<mixed> $parts */
    private function concat(array $parts): Expr
    {
        $value = $this->value(array_shift($parts));
        foreach ($parts as $part) {
            $value = new BinaryOp\Concat($value, $this->value($part));
        }

        return $value;
    }

    private function substring(Functions\SubstringFunction $node): Expr
    {
        $start = $this->value($node->firstSimpleArithmeticExpression);
        $start = $start instanceof Scalar\Int_ ? new Scalar\Int_($start->value - 1) : new BinaryOp\Minus($start, new Scalar\Int_(1));
        $arguments = [$this->value($node->stringPrimary), $start];
        if (null !== $node->secondSimpleArithmeticExpression) {
            $arguments[] = $this->value($node->secondSimpleArithmeticExpression);
        }

        return self::call('mb_substr', ...$arguments);
    }

    private function trim(Functions\TrimFunction $node): Expr
    {
        $characters = $node->trimChar;

        return self::call($node->leading ? 'ltrim' : ($node->trailing ? 'rtrim' : 'trim'), $this->value($node->stringPrimary),
            // without them, PHP also removes the tabs and the ends of line
            new Scalar\String_(false === $characters ? ' ' : $characters));
    }

    private function identity(Functions\IdentityFunction $node): Expr
    {
        $path = $node->pathExpression;
        $alias = $this->alias($path->identificationVariable);
        $association = $path->field ?? throw new NotConvertible('IDENTITY() without an association');
        $target = $this->context->doctrine->getClassMetadata($alias->entity->getAssociationTargetClass($association));
        $field = $node->fieldMapping ?? self::identifier($target);

        return self::property($alias->read($association), $field, $alias->isOptional() || Alias::isNullable($alias->entity, $association));
    }

    private function now(?string $time): Expr
    {
        $this->context->note('the current time is the one of PHP, and no longer the one of the database');

        return self::date(null === $time ? null : new Scalar\String_($time));
    }

    private function move(Functions\DateAddFunction $node, string $sign): Expr
    {
        $unit = $node->unit instanceof AST\Literal && \is_string($node->unit->value) ? strtolower($node->unit->value) : throw new NotConvertible('the unit of a date computation is not a literal');
        $count = $this->value($node->intervalExpression);
        if ([] !== $this->read($node->intervalExpression)) {
            throw new NotConvertible('a date is moved by a number that depends on the row');
        }
        $date = $this->value($node->firstDateExpression);

        return new Expr\MethodCall($date, 'modify', [new Arg($count instanceof Scalar\Int_
            ? new Scalar\String_($sign.$count->value.' '.$unit)
            : new BinaryOp\Concat(new BinaryOp\Concat(new Scalar\String_($sign), $count), new Scalar\String_(' '.$unit)))]);
    }

    /** Whether a value of SQL can be null. */
    public function isNullable(mixed $node): bool
    {
        $node = self::unwrap($node);

        return match (true) {
            $node instanceof AST\PathExpression => $this->isPathNullable($node),
            $node instanceof AST\InputParameter => $this->context->parameter($node->name)->isNullable,
            $node instanceof AST\Literal => null === $node->value,
            $node instanceof AST\CoalesceExpression => array_all($node->scalarExpressions, $this->isNullable(...)),
            $node instanceof AST\SimpleArithmeticExpression => array_any($node->arithmeticTerms, fn (mixed $term) => !\is_string($term) && $this->isNullable($term)),
            $node instanceof AST\ArithmeticTerm => array_any($node->arithmeticFactors, fn (mixed $factor) => !\is_string($factor) && $this->isNullable($factor)),
            $node instanceof AST\ArithmeticFactor => $this->isNullable($node->arithmeticPrimary),
            $node instanceof Functions\SizeFunction, $node instanceof Functions\CurrentTimestampFunction, $node instanceof Functions\CurrentDateFunction => false,
            null !== $aggregate = self::aggregate($node) => 'COUNT' !== strtoupper($aggregate->functionName),
            $node instanceof Functions\LowerFunction, $node instanceof Functions\UpperFunction, $node instanceof Functions\LengthFunction, $node instanceof Functions\TrimFunction, $node instanceof Functions\SubstringFunction => $this->isNullable($node->stringPrimary),
            $node instanceof Functions\ConcatFunction => array_any($node->concatExpressions, $this->isNullable(...)),
            $node instanceof Functions\IdentityFunction => $this->isPathNullable($node->pathExpression),
            $node instanceof Functions\DateAddFunction => $this->isNullable($node->firstDateExpression) || $this->isNullable($node->intervalExpression),
            \is_string($node) => false,
            default => true,
        };
    }

    private function isPathNullable(AST\PathExpression $path): bool
    {
        $alias = $this->alias($path->identificationVariable);

        return $alias->isMissing() || (null !== $path->field && ($alias->entity->hasAssociation($path->field)
            ? Alias::isNullable($alias->entity, $path->field)
            : true === $alias->entity->getFieldMapping($path->field)->nullable));
    }

    // Conditions

    /** @param bool $not whether the rows to keep are the ones for which the condition is false */
    public function condition(mixed $node, bool $not = false): Expr
    {
        $node = self::unwrap($node);

        return match (true) {
            $node instanceof AST\ConditionalExpression => $this->combine(self::parts($node->conditionalTerms), $not ? BinaryOp\BooleanAnd::class : BinaryOp\BooleanOr::class, $not),
            $node instanceof AST\ConditionalTerm => $this->combine(self::parts($node->conditionalFactors), $not ? BinaryOp\BooleanOr::class : BinaryOp\BooleanAnd::class, $not),
            $node instanceof AST\ConditionalFactor => $this->condition($node->conditionalPrimary, $node->not !== $not),
            $node instanceof AST\ComparisonExpression => $this->comparison($node, $not),
            $node instanceof AST\NullComparisonExpression => $this->nullComparison($node, $not),
            $node instanceof AST\LikeExpression => $this->like($node, $node->not !== $not),
            $node instanceof AST\InListExpression => $this->inList($node, $node->not !== $not),
            $node instanceof AST\InSubselectExpression => ($this->subquery)($node->subselect, $this)->contains($this, $node->expression, $node->not !== $not),
            $node instanceof AST\BetweenExpression => $this->between($node, $node->not !== $not),
            $node instanceof AST\ExistsExpression => self::negate(($this->subquery)($node->subselect, $this)->isNotEmpty(), $node->not !== $not),
            $node instanceof AST\EmptyCollectionComparisonExpression => $node->not !== $not
                ? new BinaryOp\Greater(self::call('count', $this->path($node->expression)), new Scalar\Int_(0))
                : new BinaryOp\Identical(self::call('count', $this->path($node->expression)), new Scalar\Int_(0)),
            $node instanceof AST\CollectionMemberExpression => $this->member($node, $node->not !== $not),
            $node instanceof AST\InstanceOfExpression => throw new NotConvertible('INSTANCE OF: Eyrie has no inheritance of entities'),
            default => throw new NotConvertible('no equivalent for '.self::name($node)),
        };
    }

    /**
     * @param non-empty-list<mixed>  $nodes
     * @param class-string<BinaryOp> $operator
     */
    private function combine(array $nodes, string $operator, bool $not): Expr
    {
        $conditions = array_map(fn (mixed $node) => $this->condition($node, $not), $nodes);

        return self::join($conditions, $operator);
    }

    private function comparison(AST\ComparisonExpression $node, bool $not): Expr
    {
        $operator = '!=' === $node->operator ? '<>' : $node->operator;

        return $this->compare($not ? self::OPPOSITES[$operator] : $operator, $node->leftExpression, $node->rightExpression);
    }

    private function compare(string $operator, mixed $left, mixed $right): Expr
    {
        [$left, $right] = [self::unwrap($left), self::unwrap($right)];
        foreach ([$left, $right] as $side) {
            if ($side instanceof AST\QuantifiedExpression) {
                throw new NotConvertible('no equivalent for '.strtoupper($side->type).' before a subquery');
            }
        }
        if (null !== ($this->entity($left) ?? $this->entity($right))) {
            return $this->compareEntities($operator, $left, $right);
        }
        $a = $this->valueFor($left, $right);
        $b = $this->valueFor($right, $left);
        if (\in_array($operator, ['=', '<>'], true)) {
            foreach ([[$left, $a, $b], [$right, $b, $a]] as [$node, $value, $other]) {
                if (null !== $boolean = $this->boolean($node, $value, $other, '=' === $operator)) {
                    return $boolean;
                }
            }
        }
        $comparison = match ($operator) {
            '=' => new BinaryOp\Identical($a, $b),
            '<>' => new BinaryOp\NotIdentical($a, $b),
            '<' => new BinaryOp\Smaller($a, $b),
            '<=' => new BinaryOp\SmallerOrEqual($a, $b),
            '>' => new BinaryOp\Greater($a, $b),
            '>=' => new BinaryOp\GreaterOrEqual($a, $b),
            default => throw new NotConvertible("no equivalent for the operator $operator"),
        };

        return $this->guard($comparison, $operator, [[$left, $a], [$right, $b]]);
    }

    /**
     * SQL never finds null equal to a value, nor different from it: PHP does.
     *
     * @param array{array{mixed, Expr}, array{mixed, Expr}} $sides
     */
    private function guard(Expr $comparison, string $operator, array $sides): Expr
    {
        $nullable = array_values(array_filter($sides, fn (array $side) => $this->isNullable($side[0])));
        if (array_any($sides, fn (array $side) => $side[0] instanceof AST\InputParameter && $this->context->parameter($side[0]->name)->findsNull)) {
            $nullable = [];
        } elseif ('=' === $operator) {
            // one side is enough, preferably the one that PHP knows before the query
            usort($nullable, static fn (array $a, array $b) => ($b[0] instanceof AST\InputParameter) <=> ($a[0] instanceof AST\InputParameter));
            $nullable = 2 === \count($nullable) ? [$nullable[0]] : [];
        } elseif ('<>' !== $operator) {
            $nullable = [];
        }

        return self::join([...array_map(static fn (array $side) => new BinaryOp\NotIdentical(Context::copy($side[1]), self::null()), $nullable), $comparison], BinaryOp\BooleanAnd::class);
    }

    /** `$a->open` rather than `$a->open === true`, for a column that is never null. */
    private function boolean(mixed $node, Expr $value, Expr $other, bool $isEqual): ?Expr
    {
        if (!$other instanceof Expr\ConstFetch || Types::BOOLEAN !== $this->field($node)?->type) {
            return null;
        }
        $expected = ('true' === $other->name->toLowerString()) === $isEqual;

        return $this->isNullable($node)
            ? new BinaryOp\Identical($value, self::constant($expected ? 'true' : 'false'))
            : self::negate($value, !$expected);
    }

    /**
     * The entity that a node gives, null for another value.
     *
     * @return ClassMetadata<object>|null
     */
    private function entity(mixed $node): ?ClassMetadata
    {
        if (!$node instanceof AST\PathExpression) {
            return null;
        }
        $alias = $this->alias($node->identificationVariable);
        if (null === $node->field) {
            return $alias->entity;
        }

        return $alias->entity->hasAssociation($node->field) ? $this->context->doctrine->getClassMetadata($alias->entity->getAssociationTargetClass($node->field)) : null;
    }

    private function compareEntities(string $operator, mixed $left, mixed $right): Expr
    {
        if (!\in_array($operator, ['=', '<>'], true)) {
            throw new NotConvertible('two entities are compared by their order');
        }
        if (null === $this->entity($left)) {
            [$left, $right] = [$right, $left];
        }
        $class = '=' === $operator ? BinaryOp\Identical::class : BinaryOp\NotIdentical::class;
        $parameter = $right instanceof AST\InputParameter ? $this->context->parameter($right->name) : null;
        if (null !== $parameter && $left instanceof AST\PathExpression && null !== $left->field && ParameterType::Scalar !== $parameter->type) {
            // a relation is compared with an entity
            if (ParameterType::Unknown === $parameter->type) {
                $this->context->note('the parameter compared with "'.$left->field.'" is read as an entity: compare the identifier of the relation if it is one');
            }
            [$a, $b] = [$this->value($left), $this->value($right)];
        } else {
            [$a, $b] = [$this->key($left), null === $parameter || ParameterType::Scalar === $parameter->type ? $this->key($right) : $this->keyOf($this->value($right), $this->entity($left), $parameter)];
        }

        return $this->guard(new $class($a, $b), $operator, [[$left, $a], [$right, $b]]);
    }

    /** The identifier of an entity, or the value itself. */
    public function key(mixed $node): Expr
    {
        $node = self::unwrap($node);
        $entity = $this->entity($node);
        if (null === $entity || !$node instanceof AST\PathExpression) {
            return $this->value($node);
        }
        $alias = $this->alias($node->identificationVariable);

        return self::property($this->path($node), self::identifier($entity), $alias->isOptional() || (null !== $node->field && Alias::isNullable($alias->entity, $node->field)));
    }

    /** @param ClassMetadata<object>|null $entity */
    private function keyOf(Expr $value, ?ClassMetadata $entity, Parameter $parameter): Expr
    {
        if (null === $entity) {
            return $value;
        }
        if (ParameterType::Unknown === $parameter->type) {
            $this->context->note('the parameter compared with an entity is read as an entity: remove "->'.self::identifier($entity).'" if it is an identifier');
        }

        return self::property($value, self::identifier($entity), $parameter->isNullable);
    }

    /** @param ClassMetadata<object> $entity */
    public static function identifier(ClassMetadata $entity): string
    {
        $fields = $entity->getIdentifierFieldNames();
        if (1 !== \count($fields) || $entity->hasAssociation($fields[0])) {
            throw new NotConvertible('the primary key of '.$entity->getReflectionClass()->getShortName().' is composite, or is a relation');
        }

        return $fields[0];
    }

    public function field(mixed $node): ?FieldMapping
    {
        $node = self::unwrap($node);
        if (!$node instanceof AST\PathExpression || null === $node->field) {
            return null;
        }
        $entity = $this->alias($node->identificationVariable)->entity;

        return $entity->hasAssociation($node->field) ? null : $entity->getFieldMapping($node->field);
    }

    /** The value that an UPDATE gives to a property. */
    public function assigned(AST\PathExpression $property, mixed $value): Expr
    {
        return $this->valueFor(self::unwrap($value), $property);
    }

    /** A value, in the type of the property that it is compared with. */
    private function valueFor(mixed $node, mixed $compared): Expr
    {
        $value = $this->value($node);
        if (null === $field = $this->field($compared)) {
            return $value;
        }
        $parameter = $node instanceof AST\InputParameter ? $this->context->parameter($node->name) : null;
        if ($node instanceof AST\Literal && null !== $node->value) {
            return $this->typed($value, $field);
        }
        if (null === $parameter) {
            return $value;
        }

        return match (true) {
            // Doctrine gives the identifier of an entity
            ParameterType::Entity === $parameter->type => self::property($value, $field->fieldName, $parameter->isNullable),
            ParameterType::Scalar === $parameter->type && null !== $field->enumType && !$parameter->isNullable => new Expr\StaticCall(new Name\FullyQualified($field->enumType), 'from', [new Arg($value)]),
            default => $value,
        };
    }

    private function typed(Expr $value, FieldMapping $field): Expr
    {
        $literal = $value instanceof Scalar\String_ || $value instanceof Scalar\Int_ || $value instanceof Scalar\Float_ ? $value->value : null;

        return match (true) {
            null === $literal => $value,
            null !== $field->enumType => self::enumCase($field->enumType, $literal),
            Types::BOOLEAN === $field->type => self::constant(\in_array($literal, [0, '0', 'false', ''], true) ? 'false' : 'true'),
            \in_array($field->type, self::DATES, true) => self::date(new Scalar\String_((string) $literal)),
            \in_array($field->type, [Types::INTEGER, Types::SMALLINT, Types::BIGINT], true) && \is_string($literal) && (string) (int) $literal === $literal => new Scalar\Int_((int) $literal),
            default => $value,
        };
    }

    /** @param class-string<\BackedEnum> $enum */
    private static function enumCase(string $enum, int|float|string $value): Expr
    {
        foreach (new \ReflectionEnum($enum)->getCases() as $case) {
            if ((string) $case->getBackingValue() === (string) $value) {
                return new Expr\ClassConstFetch(new Name\FullyQualified($enum), $case->name);
            }
        }

        throw new NotConvertible("$enum has no case \"$value\"");
    }

    private function nullComparison(AST\NullComparisonExpression $node, bool $not): Expr
    {
        $isNull = $node->not === $not;
        $value = self::unwrap($node->expression);
        if ($value instanceof AST\PathExpression && null === $value->field && !$this->alias($value->identificationVariable)->isOptional()) {
            throw new NotConvertible("\"$value->identificationVariable\" is compared with NULL");
        }
        $value = $this->value($value);

        return $isNull ? new BinaryOp\Identical($value, self::null()) : new BinaryOp\NotIdentical($value, self::null());
    }

    private function between(AST\BetweenExpression $node, bool $not): Expr
    {
        return $not
            ? new BinaryOp\BooleanOr($this->compare('<', $node->expression, $node->leftBetweenExpression), $this->compare('>', $node->expression, $node->rightBetweenExpression))
            : new BinaryOp\BooleanAnd($this->compare('>=', $node->expression, $node->leftBetweenExpression), $this->compare('<=', $node->expression, $node->rightBetweenExpression));
    }

    private function inList(AST\InListExpression $node, bool $not): Expr
    {
        $needle = self::unwrap($node->expression);
        $entity = $this->entity($needle);
        $list = 1 === \count($node->literals) && $node->literals[0] instanceof AST\InputParameter
            ? $this->list($this->context->parameter($node->literals[0]->name), $needle)
            : new Expr\Array_(array_map(fn (mixed $value) => new ArrayItem($this->valueFor(self::unwrap($value), $needle)), $node->literals), ['kind' => Expr\Array_::KIND_SHORT]);
        $isList = $list instanceof Expr\Array_;
        $value = $this->value($needle);
        if (null !== $entity && $needle instanceof AST\PathExpression && null === $needle->field) {
            $value = $this->key($needle);
            if (!$isList && ParameterType::Scalar !== $this->context->parameter($node->literals[0]->name)->type) {
                throw new NotConvertible('the entity itself is looked for in a list of entities: compare their identifiers');
            }
        }
        $in = self::call('in_array', $value, $list, self::constant('true'));
        if ($not && !$isList) {
            $this->context->note('NOT IN with an empty list now keeps every row, where Doctrine kept none');
        }

        // a null is in no list for SQL, and not out of it either
        return $not && $this->isNullable($needle)
            ? new BinaryOp\BooleanAnd(new BinaryOp\NotIdentical(Context::copy($value), self::null()), new Expr\BooleanNot($in))
            : self::negate($in, $not);
    }

    private function list(Parameter $parameter, mixed $needle): Expr
    {
        $list = Context::copy($parameter->value);
        $field = $this->field($needle);
        if (null !== $field?->enumType && ParameterType::Scalar === $parameter->type) {
            return self::call('array_map', new Expr\StaticCall(new Name\FullyQualified($field->enumType), 'from', [new VariadicPlaceholder()]), $list);
        }
        if (null !== $field && ParameterType::Entity === $parameter->type) {
            throw new NotConvertible('a list of entities is compared with an identifier');
        }

        return $list;
    }

    private function member(AST\CollectionMemberExpression $node, bool $not): Expr
    {
        $collection = $node->collectionValuedPathExpression;
        $alias = $this->alias($collection->identificationVariable);
        $target = $this->context->doctrine->getClassMetadata($alias->entity->getAssociationTargetClass($collection->field ?? ''));
        $variable = $this->context->variable(lcfirst($target->getReflectionClass()->getShortName()), 'member');
        $member = self::unwrap($node->entityExpression);
        $parameter = $member instanceof AST\InputParameter ? $this->context->parameter($member->name) : null;
        $value = null === $parameter || ParameterType::Scalar === $parameter->type ? $this->key($member) : $this->keyOf($this->value($member), $target, $parameter);

        return self::negate(self::call('array_any', $this->path($collection), self::closure($variable, $target, new BinaryOp\Identical(self::property(new Expr\Variable($variable), self::identifier($target), false), $value))), $not);
    }

    private function like(AST\LikeExpression $node, bool $not): Expr
    {
        if (null !== $node->escapeChar) {
            throw new NotConvertible('a LIKE with ESCAPE');
        }
        $value = $this->value($node->stringExpression);
        $pattern = self::pattern($this->value($node->stringPattern)) ?? throw new NotConvertible('the pattern of a LIKE is not "%" around a value');
        [$function, $text, $isEscaped] = $pattern;
        if (!$isEscaped) {
            $this->context->note('"%" and "_" in the value of a LIKE are now plain characters');
        }
        if (!$this->context->isPostgres) {
            // the collation of the column ignored the case
            [$value, $text] = [self::lower($value), self::lower($text)];
        }
        $like = null === $function ? new BinaryOp\Identical($value, $text) : self::call($function, $value, $text);
        if (!$not) {
            return $like;
        }
        $like = null === $function ? new BinaryOp\NotIdentical($value, $text) : new Expr\BooleanNot($like);

        return $this->isNullable($node->stringExpression) ? new BinaryOp\BooleanAnd(new BinaryOp\NotIdentical($this->value($node->stringExpression), self::null()), $like) : $like;
    }

    private static function lower(Expr $value): Expr
    {
        return match (true) {
            $value instanceof Scalar\String_ => new Scalar\String_(mb_strtolower($value->value)),
            $value instanceof Expr\FuncCall && $value->name instanceof Name && \in_array($value->name->toLowerString(), ['mb_strtolower', 'strtolower'], true) => $value,
            default => self::call('mb_strtolower', $value),
        };
    }

    /**
     * What a pattern looks for.
     *
     * @return array{?string, Expr, bool}|null the function, null for the whole text, its value, and whether it has no wildcard
     */
    private static function pattern(Expr $pattern): ?array
    {
        $parts = self::texts($pattern);
        [$start, $end] = [false, false];
        if (\is_string($parts[0] ?? null) && str_starts_with($parts[0], '%')) {
            $start = true;
            $parts[0] = substr($parts[0], 1);
        }
        $last = array_key_last($parts);
        if (null !== $last && \is_string($parts[$last]) && str_ends_with($parts[$last], '%')) {
            $end = true;
            $parts[$last] = substr($parts[$last], 0, -1);
        }
        $parts = array_values(array_filter($parts, static fn (Expr|string $part) => '' !== $part));
        $text = null;
        $isEscaped = true;
        foreach ($parts as $part) {
            if (\is_string($part)) {
                if (1 === preg_match('/[%_\\\\]/', $part)) {
                    return null;
                }
                $part = new Scalar\String_($part);
            } elseif (null !== $escaped = self::escaped($part)) {
                $part = $escaped;
            } else {
                $isEscaped = false;
            }
            $text = null === $text ? $part : new BinaryOp\Concat($text, $part);
        }
        // a pattern in a variable can hold its own "%"
        if (null === $text || (!$start && !$end && !$isEscaped)) {
            return null;
        }

        return [$start ? ($end ? 'str_contains' : 'str_ends_with') : ($end ? 'str_starts_with' : null), $text, $isEscaped];
    }

    /** @return list<Expr|string> the texts and the values of a pattern, in order */
    private static function texts(Expr $pattern): array
    {
        if ($pattern instanceof Scalar\String_) {
            return [$pattern->value];
        }
        if ($pattern instanceof BinaryOp\Concat) {
            $parts = [...self::texts($pattern->left), ...self::texts($pattern->right)];

            return array_reduce($parts, static function (array $merged, Expr|string $part): array {
                $last = array_key_last($merged);
                if (\is_string($part) && null !== $last && \is_string($merged[$last])) {
                    $merged[$last] .= $part;
                } else {
                    $merged[] = $part;
                }

                return $merged;
            }, []);
        }
        if ($pattern instanceof Scalar\InterpolatedString) {
            return array_values(array_map(static fn (Expr|InterpolatedStringPart $part) => $part instanceof Expr ? $part : $part->value, $pattern->parts));
        }

        return [$pattern];
    }

    /** The value whose wildcards the code escaped: Eyrie does it. */
    private static function escaped(Expr $value): ?Expr
    {
        return $value instanceof Expr\FuncCall && $value->name instanceof Name && 'addcslashes' === $value->name->toLowerString()
            && ($value->args[0] ?? null) instanceof Arg && ($value->args[1] ?? null) instanceof Arg && $value->args[1]->value instanceof Scalar\String_
            && str_contains($value->args[1]->value->value, '%') && str_contains($value->args[1]->value->value, '_') ? $value->args[0]->value : null;
    }

    /** Whether a condition can only keep a row that has the entity of an alias, or of one read through it. */
    public function requires(mixed $node, Alias $alias, bool $not = false): bool
    {
        $node = self::unwrap($node);
        $every = fn (array $nodes, bool $all) => $all
            ? array_all($nodes, fn (mixed $child) => $this->requires($child, $alias, $not))
            : array_any($nodes, fn (mixed $child) => $this->requires($child, $alias, $not));

        return match (true) {
            $node instanceof AST\ConditionalExpression => $every($node->conditionalTerms, !$not),
            $node instanceof AST\ConditionalTerm => $every($node->conditionalFactors, $not),
            $node instanceof AST\ConditionalFactor => $this->requires($node->conditionalPrimary, $alias, $node->not !== $not),
            $node instanceof AST\ComparisonExpression => $this->isNullWithout($node->leftExpression, $alias) || $this->isNullWithout($node->rightExpression, $alias),
            $node instanceof AST\NullComparisonExpression => $node->not !== $not && $this->isNullWithout($node->expression, $alias),
            $node instanceof AST\LikeExpression => $this->isNullWithout($node->stringExpression, $alias),
            $node instanceof AST\InListExpression, $node instanceof AST\BetweenExpression => $this->isNullWithout($node->expression, $alias),
            default => false,
        };
    }

    private function isNullWithout(mixed $node, Alias $alias): bool
    {
        $node = self::unwrap($node);
        if ($node instanceof AST\PathExpression) {
            for ($read = $this->aliases[$node->identificationVariable] ?? null; null !== $read; $read = $read->parent) {
                if ($read === $alias) {
                    return true;
                }
            }

            return false;
        }

        return match (true) {
            $node instanceof AST\SimpleArithmeticExpression => array_any($node->arithmeticTerms, fn (mixed $term) => $this->isNullWithout($term, $alias)),
            $node instanceof AST\ArithmeticTerm => array_any($node->arithmeticFactors, fn (mixed $factor) => $this->isNullWithout($factor, $alias)),
            $node instanceof AST\ArithmeticFactor => $this->isNullWithout($node->arithmeticPrimary, $alias),
            $node instanceof Functions\LowerFunction, $node instanceof Functions\UpperFunction, $node instanceof Functions\LengthFunction, $node instanceof Functions\TrimFunction, $node instanceof Functions\SubstringFunction => $this->isNullWithout($node->stringPrimary, $alias),
            $node instanceof Functions\IdentityFunction => $this->isNullWithout($node->pathExpression, $alias),
            default => false,
        };
    }

    /**
     * The parts of an AND or of an OR: there is always one.
     *
     * @param array<mixed> $nodes
     *
     * @return non-empty-list<mixed>
     */
    public static function parts(array $nodes): array
    {
        return [] === $nodes ? throw new NotConvertible('an empty condition') : array_values($nodes);
    }

    // Nodes

    /**
     * @param non-empty-list<Expr>   $conditions
     * @param class-string<BinaryOp> $operator
     */
    public static function join(array $conditions, string $operator = BinaryOp\BooleanAnd::class): Expr
    {
        $joined = array_shift($conditions);
        foreach ($conditions as $condition) {
            $joined = new $operator($joined, $condition);
        }

        return $joined;
    }

    public static function negate(Expr $condition, bool $not = true): Expr
    {
        return $not ? new Expr\BooleanNot($condition) : $condition;
    }

    public static function call(string $function, Expr ...$arguments): Expr\FuncCall
    {
        return new Expr\FuncCall(new Name($function), array_map(static fn (Expr $argument) => new Arg($argument), array_values($arguments)));
    }

    public static function constant(string $name): Expr\ConstFetch
    {
        return new Expr\ConstFetch(new Name($name));
    }

    public static function null(): Expr\ConstFetch
    {
        return self::constant('null');
    }

    /** @param ClassMetadata<object> $entity */
    public static function closure(string $variable, ClassMetadata $entity, Expr $body): Expr\ArrowFunction
    {
        return new Expr\ArrowFunction(['expr' => $body, 'params' => [new \PhpParser\Node\Param(new Expr\Variable($variable), type: new Name\FullyQualified($entity->getName()))]]);
    }

    private static function property(Expr $value, string $name, bool $isOptional): Expr
    {
        return $isOptional ? new Expr\NullsafePropertyFetch($value, $name) : new Expr\PropertyFetch($value, $name);
    }

    private static function date(?Expr $text): Expr\New_
    {
        return new Expr\New_(new Name\FullyQualified(\DateTimeImmutable::class), null === $text ? [] : [new Arg($text)]);
    }

    private static function name(mixed $node): string
    {
        return \is_object($node) ? new \ReflectionClass($node)->getShortName() : get_debug_type($node);
    }
}
