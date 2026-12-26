<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Doctrine\ORM\Query\AST;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\Phase2OptimizableConditional;
use PhpParser\Node\Arg;
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\Int_;
use PhpParser\NodeFinder;

/**
 * The FROM, the joins and the WHERE of a query or of a subquery. SQL gives a row for each entity of a joined collection, and
 * Eyrie a single one: a condition on a collection becomes an `array_any()`.
 *
 * @internal
 *
 * @phpstan-type Joined array{parent: string, association: string|null, isInner: bool, with: Node|Phase2OptimizableConditional|null, class: class-string|null}
 */
final class Statement
{
    public readonly Alias $root;
    /** @var array<string, Alias> */
    public readonly array $aliases;
    public readonly Expressions $expressions;

    /**
     * @param class-string          $entity
     * @param array<string, Joined> $joins  by alias
     */
    private function __construct(private readonly Context $context, string $entity, string $root, array $joins, private readonly ?AST\Subselect $subselect = null, ?Expressions $around = null)
    {
        $metadata = $context->doctrine->getClassMetadata($entity);
        $this->root = new Alias($root, self::variable($context, $root, $metadata), $metadata);
        $aliases = [$root => $this->root];
        while ([] !== $joins) {
            $known = array_filter($joins, static fn (array $join) => isset($aliases[$join['parent']]));
            if ([] === $known) {
                throw new NotConvertible('a join from an unknown alias');
            }
            foreach ($known as $name => $join) {
                $parent = $aliases[$join['parent']];
                $class = $join['class'] ?? $parent->entity->getAssociationTargetClass($join['association'] ?? '');
                $metadata = $context->doctrine->getClassMetadata($class);
                $aliases[$name] = new Alias($name, self::variable($context, $name, $metadata), $metadata, $parent, $join['association'], $join['isInner'], $join['with']);
            }
            $joins = array_diff_key($joins, $known);
        }
        $this->aliases = $aliases;
        $this->expressions = new Expressions($context, $aliases + ($around->aliases ?? []), static fn (AST\Subselect $select, Expressions $expressions) => self::subquery($context, $select, $expressions));
    }

    /** @param ClassMetadata<object> $entity */
    private static function variable(Context $context, string $alias, ClassMetadata $entity): string
    {
        return $context->variable($alias, lcfirst($entity->getReflectionClass()->getShortName()));
    }

    /** @param bool $isByRow whether each row of a joined collection counts, and not only the entities of the FROM */
    public static function select(Context $context, AST\SelectStatement $select, bool $isByRow): self
    {
        [$class, $root, $joins] = self::from($select->fromClause->identificationVariableDeclarations);

        return self::build($context, $class, $root, $joins, $isByRow);
    }

    /** @param class-string $class */
    public static function of(Context $context, string $class, string $root): self
    {
        return new self($context, $class, $root, []);
    }

    /**
     * @param class-string          $class
     * @param array<string, Joined> $joins
     */
    private static function build(Context $context, string $class, string $root, array $joins, bool $isByRow, ?AST\Subselect $subselect = null, ?Expressions $around = null): self
    {
        // the rows of a one-to-many are the ones of its entity, which knows its owner
        while ($isByRow) {
            $entity = $context->doctrine->getClassMetadata($class);
            $name = array_find_key($joins, static fn (array $join) => $join['isInner'] && $join['parent'] === $root && null !== $join['association'] && $entity->getAssociationMapping($join['association']) instanceof OneToManyAssociationMapping);
            if (null === $name) {
                break;
            }
            $mapping = $entity->getAssociationMapping($joins[$name]['association'] ?? '');
            $joins[$root] = ['parent' => $name, 'association' => $mapping instanceof OneToManyAssociationMapping ? $mapping->mappedBy : null, 'isInner' => true, 'with' => $joins[$name]['with'], 'class' => null];
            unset($joins[$name]);
            [$class, $root] = [$mapping->targetEntity, $name];
        }

        return new self($context, $class, $root, $joins, $subselect, $around);
    }

    private static function subquery(Context $context, AST\Subselect $select, Expressions $around): self
    {
        if (null !== $select->groupByClause || null !== $select->havingClause) {
            throw new NotConvertible('a subquery with GROUP BY');
        }
        [$class, $root, $joins] = self::from($select->subselectFromClause->identificationVariableDeclarations);
        $aggregate = Expressions::aggregate($select->simpleSelectClause->simpleSelectExpression->expression);
        $statement = self::build($context, $class, $root, $joins, null !== $aggregate && !self::ignoresRepetition($aggregate), $select, $around);
        $statement->where($select->whereClause?->conditionalExpression);

        return $statement;
    }

    /**
     * @param array<mixed> $declarations
     *
     * @return array{class-string, string, array<string, Joined>}
     */
    private static function from(array $declarations): array
    {
        $class = $root = null;
        $joins = [];
        foreach ($declarations as $declaration) {
            $range = $declaration instanceof AST\IdentificationVariableDeclaration ? $declaration->rangeVariableDeclaration : null;
            if (!$declaration instanceof AST\IdentificationVariableDeclaration || null === $range) {
                throw new NotConvertible('no equivalent for this FROM');
            }
            if (null !== $declaration->indexBy) {
                throw new NotConvertible('INDEX BY in a query: use array_column() on the result');
            }
            if (null === $root) {
                [$class, $root] = [self::className($range), $range->aliasIdentificationVariable];
            } else {
                $joins[$range->aliasIdentificationVariable] = ['parent' => $root, 'association' => null, 'isInner' => true, 'with' => null, 'class' => self::className($range)];
            }
            foreach ($declaration->joins as $join) {
                $joined = $join instanceof AST\Join ? $join->joinAssociationDeclaration : null;
                if (!$join instanceof AST\Join || null === $joined) {
                    throw new NotConvertible('no equivalent for this join');
                }
                $isInner = AST\Join::JOIN_TYPE_INNER === $join->joinType;
                if ($joined instanceof AST\RangeVariableDeclaration) {
                    $joins[$joined->aliasIdentificationVariable] = ['parent' => $root, 'association' => null, 'isInner' => $isInner, 'with' => $join->conditionalExpression, 'class' => self::className($joined)];
                } elseif ($joined instanceof AST\JoinAssociationDeclaration && null === $joined->indexBy) {
                    $path = $joined->joinAssociationPathExpression;
                    $joins[$joined->aliasIdentificationVariable] = ['parent' => $path->identificationVariable, 'association' => $path->associationField, 'isInner' => $isInner, 'with' => $join->conditionalExpression, 'class' => null];
                } else {
                    throw new NotConvertible('no equivalent for this join');
                }
            }
        }

        return null === $class ? throw new NotConvertible('a query without FROM') : [$class, $root, $joins];
    }

    /** @return class-string */
    private static function className(AST\RangeVariableDeclaration $range): string
    {
        return class_exists($range->abstractSchemaName) ? $range->abstractSchemaName : throw new NotConvertible("the class $range->abstractSchemaName is not found");
    }

    /** Whether an aggregate gives the same value when a join repeats its rows. */
    public static function ignoresRepetition(AST\AggregateExpression $aggregate): bool
    {
        return $aggregate->isDistinct || \in_array(strtoupper($aggregate->functionName), ['MIN', 'MAX'], true);
    }

    /** @return list<Alias> the joins whose rows repeat the entities of the root */
    public function collections(): array
    {
        return array_values(array_filter($this->aliases, fn (Alias $alias) => $alias->hasClosure() && $alias !== $this->root));
    }

    // Conditions

    public function where(Node|Phase2OptimizableConditional|null $condition): void
    {
        $conditions = self::conjunctions($condition);
        foreach ($this->aliases as $alias) {
            if ($alias->hasClosure()) {
                continue;
            }
            if (null !== $alias->with) {
                if (!$alias->isInner) {
                    throw new NotConvertible("the left join of \"$alias->name\" has a condition");
                }
                $conditions = [...$conditions, ...self::conjunctions($alias->with)];
            }
            // an inner join leaves out the rows without the entity
            if ($alias->isInner && $alias->isOptional() && !array_any($conditions, fn (mixed $c) => $this->expressions->requires($c, $alias))) {
                $alias->owner()->conditions[] = static fn () => new BinaryOp\NotIdentical($alias->path(), Expressions::null());
            }
        }
        $closures = array_map($this->closures(...), $conditions);
        $uses = array_count_values(array_merge(...array_map(static fn (array $aliases) => array_map(static fn (Alias $a) => $a->name, $aliases), $closures)));
        foreach ($conditions as $i => $node) {
            $deepest = $this->deepest($node, $closures[$i]);
            if (null !== $deepest) {
                $deepest->conditions[] = fn () => $this->expressions->condition($node);
                continue;
            }
            $isAlone = array_all($closures[$i], static fn (Alias $alias) => 1 === $uses[$alias->name]);
            if ($isAlone && null !== $absent = $this->absent($node)) {
                $absent->isAbsent = true;
                continue;
            }
            $or = Expressions::unwrap($node);
            if (!$isAlone || !$or instanceof AST\ConditionalExpression) {
                throw new NotConvertible('a condition on a left join also keeps the rows without it');
            }
            foreach ($closures[$i] as $closure) {
                $closure->isSplit = true;
                if ($closure->isSelected) {
                    $this->context->note("the whole collection \"$closure->association\" is loaded, where the query kept a part of it");
                }
            }
            // a row is kept by one of the parts, each on its own collection
            $parts = Expressions::parts($or->conditionalTerms);
            $this->root->conditions[] = function () use ($parts): Expr {
                $conditions = array_map($this->part(...), $parts);

                return Expressions::join($conditions, BinaryOp\BooleanOr::class);
            };
        }
    }

    /** @return list<mixed> the conditions joined by AND */
    private static function conjunctions(mixed $condition): array
    {
        $condition = Expressions::unwrap($condition);

        return match (true) {
            null === $condition => [],
            $condition instanceof AST\ConditionalTerm => array_merge(...array_map(self::conjunctions(...), array_values($condition->conditionalFactors))),
            default => [$condition],
        };
    }

    /** @return list<Alias> the closures of this query that a condition needs, the deepest first */
    private function closures(mixed $node): array
    {
        $closures = [];
        foreach (array_intersect_key($this->expressions->read($node), $this->aliases) as $alias) {
            foreach ($alias->closures() as $closure) {
                $closures[$closure->name] = $closure;
            }
        }
        usort($closures, static fn (Alias $a, Alias $b) => \count($b->closures()) <=> \count($a->closures()));

        return $closures;
    }

    /**
     * The closure where a condition is written, null when it also concerns the rows without one of the collections.
     *
     * @param list<Alias> $closures
     */
    private function deepest(mixed $node, array $closures): ?Alias
    {
        if ([] === $closures) {
            return $this->root;
        }
        foreach ($closures as $closure) {
            if (!\in_array($closure, $closures[0]->closures(), true)) {
                return null;
            }
            if (!$closure->isInner && !$this->expressions->requires($node, $closure)) {
                return null;
            }
        }

        return $closures[0];
    }

    /** The left join of a condition such as `t.id IS NULL`. */
    private function absent(mixed $node): ?Alias
    {
        $node = Expressions::unwrap($node);
        $path = $node instanceof AST\NullComparisonExpression && !$node->not ? Expressions::unwrap($node->expression) : null;
        if (!$path instanceof AST\PathExpression) {
            return null;
        }
        $alias = $this->aliases[$path->identificationVariable] ?? null;

        return null !== $alias && $alias !== $this->root && $alias->hasClosure() && !$alias->isInner && [] === $alias->children
            && (null === $path->field || $alias->entity->isIdentifier($path->field)) ? $alias : null;
    }

    private function part(mixed $node): Expr
    {
        $closure = $this->deepest($node, $this->closures($node)) ?? throw new NotConvertible('a condition reads several joined collections');
        $condition = $this->expressions->condition($node);
        for (; $closure !== $this->root && null !== $closure->parent; $closure = $closure->parent->owner()) {
            $condition = $this->exists($closure, [$condition]);
        }

        return $condition;
    }

    /** @return list<Expr> what the closure of an alias checks, with the collections joined to it */
    private function required(Alias $owner): array
    {
        $conditions = array_map(static fn (\Closure $condition) => $condition(), $owner->conditions);
        foreach ($this->collections() as $alias) {
            if ($alias->parent?->owner() !== $owner) {
                continue;
            }
            if ($alias->isAbsent) {
                $conditions[] = $this->isAbsent($alias);
                continue;
            }
            $inner = $this->required($alias);
            if ($alias->isInner || [] !== $inner) {
                $conditions[] = $this->exists($alias, $inner);
            }
        }

        return $conditions;
    }

    /** @param list<Expr> $conditions */
    private function exists(Alias $alias, array $conditions): Expr
    {
        if (null !== $alias->with) {
            array_unshift($conditions, $this->expressions->condition($alias->with));
        }
        $closure = [] === $conditions ? null : Expressions::closure($alias->variable, $alias->entity, Expressions::join($conditions));
        if (null === $alias->association || null === $alias->parent) {
            return new Expr\MethodCall($this->source($alias->entity), 'any', null === $closure ? [] : [new Arg($closure)]);
        }

        $collection = $alias->parent->read($alias->association);

        return null === $closure ? new BinaryOp\Greater(Expressions::call('count', $collection), new Int_(0)) : Expressions::call('array_any', $collection, $closure);
    }

    private function isAbsent(Alias $alias): Expr
    {
        return null !== $alias->with || null === $alias->association || null === $alias->parent
            ? new Expr\BooleanNot($this->exists($alias, []))
            : new BinaryOp\Identical(Expressions::call('count', $alias->parent->read($alias->association)), new Int_(0));
    }

    /** What include() keeps of a joined collection: null for all of it. */
    public function filter(Alias $alias): ?Expr
    {
        $conditions = $this->required($alias);
        if (null !== $alias->with) {
            array_unshift($conditions, $this->expressions->condition($alias->with));
        }

        return [] === $conditions ? null : Expressions::closure($alias->variable, $alias->entity, Expressions::join($conditions));
    }

    // The query

    /** @param ClassMetadata<object> $entity */
    private function source(ClassMetadata $entity): Expr
    {
        return new Expr\MethodCall($this->context->database(), 'from', [new Arg(new Expr\ClassConstFetch(new Name\FullyQualified($entity->getName()), 'class'))]);
    }

    public function closure(Expr $body): Arg
    {
        $finder = new NodeFinder();
        $own = array_map(static fn (Param $parameter) => $parameter->var, $finder->findInstanceOf([$body], Param::class));
        $own = array_column($own, 'name');
        foreach ($this->collections() as $alias) {
            if (!\in_array($alias->variable, $own, true) && null !== $finder->findFirst([$body], static fn (AstNode $node) => $node instanceof Expr\Variable && $node->name === $alias->variable)) {
                throw new NotConvertible("\"$alias->name\" is a joined collection, and is read outside of a condition");
            }
        }

        return new Arg(Expressions::closure($this->root->variable, $this->root->entity, $body));
    }

    public function condition(): ?Expr
    {
        $conditions = $this->required($this->root);

        return [] === $conditions ? null : Expressions::join($conditions);
    }

    /** `$db->from(...)->where(...)`. */
    public function query(): Expr
    {
        $query = $this->source($this->root->entity);
        $condition = $this->condition();

        return null === $condition ? $query : new Expr\MethodCall($query, 'where', [$this->closure($condition)]);
    }

    /** The value of an aggregate over the whole query. */
    public function aggregated(AST\AggregateExpression $aggregate): Expr
    {
        $argument = $aggregate->pathExpression;
        $isCount = 'COUNT' === strtoupper($aggregate->functionName);
        $isKey = $isCount && $this->isRoot($argument);
        if ([] !== $this->collections() && !self::ignoresRepetition($aggregate)) {
            throw new NotConvertible('an aggregate counts the rows of a joined collection');
        }
        $query = $this->query();
        if ($isKey) {
            return new Expr\MethodCall($query, 'count');
        }
        if ($isCount) {
            if ($this->expressions->isNullable($argument)) {
                $query = new Expr\MethodCall($query, 'where', [$this->closure(new BinaryOp\NotIdentical($this->expressions->value($argument), Expressions::null()))]);
            }
            if ($aggregate->isDistinct) {
                $query = new Expr\MethodCall(new Expr\MethodCall($query, 'select', [$this->closure($this->expressions->key($argument))]), 'distinct');
            }

            return new Expr\MethodCall($query, 'count');
        }
        if ($aggregate->isDistinct && !\in_array(strtoupper($aggregate->functionName), ['MIN', 'MAX'], true)) {
            throw new NotConvertible('SUM(DISTINCT) and AVG(DISTINCT) have no equivalent');
        }
        $method = match (strtoupper($aggregate->functionName)) {
            'SUM' => 'sum',
            'AVG' => 'average',
            'MIN' => 'min',
            'MAX' => 'max',
            default => throw new NotConvertible('no equivalent for '.$aggregate->functionName.'()'),
        };
        if ('sum' === $method) {
            $this->context->note('sum() returns 0 without any row, where SUM returned null');
        }

        return new Expr\MethodCall($query, $method, [$this->closure($this->expressions->value($argument))]);
    }

    /** Whether a node is the entity of the root, or its primary key. */
    public function isRoot(mixed $node): bool
    {
        $node = Expressions::unwrap($node);
        if (\is_string($node)) {
            return $node === $this->root->name;
        }

        return ($node instanceof AST\Literal && null !== $node->value)
            || ($node instanceof AST\PathExpression && $node->identificationVariable === $this->root->name && (null === $node->field || [$node->field] === $this->root->entity->getIdentifierFieldNames()));
    }

    // As a subquery

    /** `EXISTS (...)`. */
    public function isNotEmpty(): Expr
    {
        $condition = $this->condition();
        $closure = null === $condition ? null : Expressions::closure($this->root->variable, $this->root->entity, $condition);

        return new Expr\MethodCall($this->source($this->root->entity), 'any', null === $closure ? [] : [new Arg($closure)]);
    }

    /** `needle IN (...)`. */
    public function contains(Expressions $around, mixed $needle, bool $not): Expr
    {
        $selected = $this->subselect?->simpleSelectClause->simpleSelectExpression->expression;
        if (null === $selected || null !== Expressions::aggregate($selected)) {
            throw new NotConvertible('an aggregate in the subquery of an IN');
        }
        $read = Expressions::unwrap($selected);
        $isSelectedNullable = $this->expressions->isNullable(\is_string($read) ? new AST\PathExpression(AST\PathExpression::TYPE_STATE_FIELD, $read) : $read);
        $value = \is_string($read) ? $this->expressions->key(new AST\PathExpression(AST\PathExpression::TYPE_STATE_FIELD, $read)) : $this->expressions->key($read);
        if ($not && $isSelectedNullable) {
            $this->context->note('NOT IN found nothing as soon as the subquery returned a null: it now ignores them');
        }
        $needleValue = $around->key($needle);
        $isCorrelated = [] !== array_diff_key($this->expressions->read($this->subselect), $this->aliases);
        if ($isCorrelated) {
            $conditions = [...$this->required($this->root), new BinaryOp\Identical($value, $needleValue)];
            if ($isSelectedNullable) {
                array_unshift($conditions, new BinaryOp\NotIdentical(Context::copy($value), Expressions::null()));
            }
            $closure = Expressions::closure($this->root->variable, $this->root->entity, Expressions::join($conditions));
            $in = new Expr\MethodCall($this->source($this->root->entity), 'any', [new Arg($closure)]);
        } else {
            $query = $this->query();
            if ($isSelectedNullable) {
                $query = new Expr\MethodCall($query, 'where', [$this->closure(new BinaryOp\NotIdentical(Context::copy($value), Expressions::null()))]);
            }
            $in = Expressions::call('in_array', $needleValue, new Expr\MethodCall(new Expr\MethodCall($query, 'select', [$this->closure($value)]), 'toList'), Expressions::constant('true'));
        }

        return $not && $around->isNullable($needle)
            ? new BinaryOp\BooleanAnd(new BinaryOp\NotIdentical(Context::copy($needleValue), Expressions::null()), new Expr\BooleanNot($in))
            : Expressions::negate($in, $not);
    }

    /** A subquery that gives one value. */
    public function value(): Expr
    {
        $aggregate = Expressions::aggregate($this->subselect?->simpleSelectClause->simpleSelectExpression->expression);

        return $this->aggregated($aggregate ?? throw new NotConvertible('a subquery gives a value that is not an aggregate'));
    }
}
