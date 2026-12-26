<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\FieldMapping;
use Doctrine\ORM\Query\AST;
use Doctrine\ORM\Query\AST\Functions\IdentityFunction;
use Doctrine\ORM\Query\QueryException;
use PhpParser\BuilderHelpers;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;

/**
 * Converts a DQL query to the closures of Eyrie: Doctrine parses it, without any database.
 *
 * @internal
 */
final readonly class QueryTranslator
{
    public const string LIMITED_ROWS = 'take() and skip() count the entities, where LIMIT counted the rows of the joined collection';
    /** getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR) */
    public const string SCALAR_OR_NULL = 'getOneOrNullScalarResult';

    private const array TYPES = [
        Types::STRING => 'string', Types::TEXT => 'string', Types::GUID => 'string', Types::DECIMAL => 'string',
        Types::INTEGER => 'int', Types::SMALLINT => 'int', Types::BIGINT => 'int', Types::BOOLEAN => 'bool', Types::FLOAT => 'float',
        Types::DATE_IMMUTABLE => '\DateTimeImmutable', Types::DATETIME_IMMUTABLE => '\DateTimeImmutable', Types::DATETIMETZ_IMMUTABLE => '\DateTimeImmutable',
    ];

    /** @param bool $isPostgres the other databases ignore the case in LIKE, and sort null first */
    public function __construct(private EntityManagerInterface $doctrine, private bool $isPostgres = true)
    {
    }

    /**
     * @param array<array-key, Parameter> $parameters by name or position
     * @param Expr                        $database   how the code reads its `Eyrie\Database`
     * @param string|null                 $method     the method of Doctrine that runs the query, null for the query itself
     *
     * @throws NotConvertible
     */
    public function translate(string $dql, array $parameters, Expr $database, ?string $method = 'getResult', ?Expr $offset = null, ?Expr $limit = null): Conversion
    {
        try {
            $statement = $this->doctrine->createQuery($dql)->getAST();
        } catch (QueryException $e) {
            throw new NotConvertible('Doctrine refuses the query: '.$e->getMessage(), previous: $e);
        }
        $context = new Context($this->doctrine, $database, $parameters, $this->isPostgres);
        $code = match (true) {
            $statement instanceof AST\SelectStatement => $this->select($context, $statement, $method, $offset, $limit),
            $statement instanceof AST\UpdateStatement => $this->update($context, $statement),
            default => $this->delete($context, $statement),
        };

        return new Conversion($code, array_keys($context->notes));
    }

    private function delete(Context $context, AST\DeleteStatement $delete): Expr
    {
        $statement = Statement::of($context, self::className($delete->deleteClause->abstractSchemaName), $delete->deleteClause->aliasIdentificationVariable);
        $statement->where($delete->whereClause?->conditionalExpression);

        return new Expr\MethodCall($statement->query(), 'delete');
    }

    private function update(Context $context, AST\UpdateStatement $update): Expr
    {
        $statement = Statement::of($context, self::className($update->updateClause->abstractSchemaName), $update->updateClause->aliasIdentificationVariable);
        $statement->where($update->whereClause?->conditionalExpression);
        $values = [];
        foreach ($update->updateClause->updateItems as $item) {
            if (!$item instanceof AST\UpdateItem) {
                throw new NotConvertible('no equivalent for this SET');
            }
            $values[] = new ArrayItem($statement->expressions->assigned($item->pathExpression, $item->newValue), new String_($item->pathExpression->field ?? ''));
        }

        return new Expr\MethodCall($statement->query(), 'update', [$statement->closure(self::list($values))]);
    }

    /** @return class-string */
    private static function className(string $name): string
    {
        return class_exists($name) ? $name : throw new NotConvertible("the class $name is not found");
    }

    private function select(Context $context, AST\SelectStatement $select, ?string $method, ?Expr $offset, ?Expr $limit): Expr
    {
        $items = [];
        foreach ($select->selectClause->selectExpressions as $item) {
            if (!$item instanceof AST\SelectExpression || $item->expression instanceof AST\PartialObjectExpression) {
                throw new NotConvertible('a partial entity');
            }
            $items[] = $item;
        }
        $visible = array_values(array_filter($items, static fn (AST\SelectExpression $item) => !$item->hiddenAliasResultVariable));
        $entities = array_values(array_filter(array_map(static fn (AST\SelectExpression $item) => $item->expression, $visible), is_string(...)));
        if ([] !== $entities && \count($entities) !== \count($visible)) {
            throw new NotConvertible('an entity and computed values are selected together: use two queries, or a projection');
        }
        $aggregates = [...self::aggregates($items), ...self::aggregates($select->havingClause), ...self::aggregates($select->orderByClause)];
        $groups = array_values($select->groupByClause->groupByItems ?? []);
        $statement = Statement::select($context, $select, false);
        $isByEntity = [] !== $groups && self::isByEntity($statement, $groups, $aggregates);
        $isRepeated = !$select->selectClause->isDistinct && ([] === $aggregates || !array_all($aggregates, Statement::ignoresRepetition(...)));
        $read = $statement->expressions->read([$items, $select->groupByClause, $select->havingClause, $select->orderByClause]);
        $isByRow = [] === $entities && !$isByEntity && ($isRepeated || array_any($read, static fn (Alias $alias) => $alias->owner() !== $statement->root));
        if ($isByRow) {
            $statement = Statement::select($context->restarted(), $select, true);
        }
        foreach ($entities as $name) {
            $alias = $statement->aliases[$name] ?? throw new NotConvertible("\"$name\" is selected, and is not an entity");
            $alias->isSelected = true;
        }
        $statement->where($select->whereClause?->conditionalExpression);
        if ($isByRow && $isRepeated && [] !== $statement->collections() && [] === $aggregates) {
            throw new NotConvertible('values are selected for each row of a joined collection');
        }

        if ([] !== $groups && !$isByEntity) {
            return $this->groups($context, $statement, $select, $visible, $groups, $method, $offset, $limit);
        }
        if ([] === $groups && [] !== $aggregates) {
            return null === $select->havingClause ? $this->aggregate($statement, $visible, $method, $offset) : throw new NotConvertible('HAVING without GROUP BY');
        }
        $expressions = $statement->expressions;
        if ($isByEntity) {
            $expressions = $expressions->knowing(static function (mixed $node) use ($statement): ?Expr {
                $aggregate = Expressions::aggregate($node);

                return null === $aggregate ? null : Expressions::call('count', self::counted($statement, $aggregate) ?? throw new NotConvertible('an aggregate of a joined collection'));
            });
        }
        $expressions = $this->named($expressions, $items);
        if (null !== $having = $select->havingClause) {
            $statement->root->conditions[] = static fn () => $expressions->condition($having->conditionalExpression);
        }
        $query = $statement->query();
        if ([] !== $entities) {
            if ($entities[0] !== $statement->root->name && !\in_array($statement->root->name, $entities, true)) {
                throw new NotConvertible('the entity of the FROM is not selected');
            }
            foreach ($this->includes($context, $statement) as $include) {
                $query = new Expr\MethodCall($query, 'include', $include);
            }
        }
        $query = $this->order($context, $query, $select, $statement, $expressions, [] !== $entities);
        $isLimited = null !== $limit || null !== $offset;
        if ($isLimited && [] !== $statement->collections() && !$isByEntity) {
            $context->note(self::LIMITED_ROWS);
        }
        $query = self::limit($query, $offset, $limit);
        if ([] !== $entities) {
            return $this->run($context, $query, $method, false, self::isUnique($statement, $select), $limit);
        }
        $isSingle = \in_array($method, ['getSingleScalarResult', self::SCALAR_OR_NULL, 'getSingleColumnResult'], true);
        $query = new Expr\MethodCall($query, 'select', [$statement->closure($this->projection($expressions, $visible, $isSingle))]);
        if ($select->selectClause->isDistinct) {
            $query = new Expr\MethodCall($query, 'distinct');
        }

        return $this->run($context, $query, $method, true, self::isUnique($statement, $select), $limit, $expressions->isNullable($visible[0]->expression ?? null));
    }

    /** @return list<AST\AggregateExpression> the aggregates of a node, without the ones of its subqueries */
    private static function aggregates(mixed $node): array
    {
        if (null !== $aggregate = Expressions::aggregate($node)) {
            return [$aggregate];
        }
        if ($node instanceof AST\Subselect || (!\is_array($node) && !$node instanceof AST\Node)) {
            return [];
        }

        return array_merge(...array_map(self::aggregates(...), array_values((array) $node)));
    }

    /**
     * Whether each group is an entity of the FROM, whose joined collections are counted.
     *
     * @param list<mixed>                   $groups
     * @param list<AST\AggregateExpression> $aggregates
     */
    private static function isByEntity(Statement $statement, array $groups, array $aggregates): bool
    {
        return array_any($groups, $statement->isRoot(...))
            && array_all($groups, static fn (mixed $group) => array_all($statement->expressions->read($group), static fn (Alias $alias) => $alias->owner() === $statement->root))
            && array_all($aggregates, static fn (AST\AggregateExpression $aggregate) => null !== self::counted($statement, $aggregate));
    }

    /** The collection whose entities are counted: `COUNT(c.id)`. */
    private static function counted(Statement $statement, AST\AggregateExpression $aggregate): ?Expr
    {
        $argument = Expressions::unwrap($aggregate->pathExpression);
        $name = $argument instanceof AST\PathExpression ? $argument->identificationVariable : $argument;
        $alias = \is_string($name) ? $statement->aliases[$name] ?? null : null;
        $collections = $statement->collections();
        if (null === $alias || null === $alias->association || null !== $alias->with || !\in_array($alias, $collections, true) || $alias->parent?->owner() !== $statement->root
            || 'COUNT' !== strtoupper($aggregate->functionName) || [] !== $alias->conditions || $alias->isSplit || $alias->isAbsent || (1 !== \count($collections) && !$aggregate->isDistinct)
            || ($argument instanceof AST\PathExpression && null !== $argument->field && !$alias->entity->isIdentifier($argument->field))) {
            return null;
        }

        return $alias->parent->read($alias->association);
    }

    /**
     * Reads the names given in the SELECT.
     *
     * @param list<AST\SelectExpression> $items
     */
    private function named(Expressions $expressions, array $items): Expressions
    {
        $known = $expressions->known;
        $named = [];
        foreach ($items as $item) {
            if (null !== $item->fieldIdentificationVariable) {
                $named[$item->fieldIdentificationVariable] = $item->expression;
            }
        }

        return $expressions->knowing(static function (mixed $node) use (&$expressions, $known, $named): ?Expr {
            if (\is_string($node) && isset($named[$node])) {
                $node = Expressions::unwrap($named[$node]);

                return (null === $known ? null : $known($node)) ?? $expressions->value($node);
            }

            return null === $known ? null : $known($node);
        });
    }

    // Entities

    /** @return list<list<Arg>> the arguments of each include() */
    private function includes(Context $context, Statement $statement): array
    {
        return array_map(static fn (array $closures) => array_map(static fn (Expr $closure) => new Arg($closure), $closures), $this->loaded($context, $statement, $statement->root));
    }

    /** @return list<non-empty-list<Expr>> the closures that load what is selected from an alias */
    private function loaded(Context $context, Statement $statement, Alias $owner): array
    {
        $paths = $loads = [];
        foreach ($statement->aliases as $alias) {
            if (!$alias->isSelected || $alias === $statement->root || null === $alias->association || null === $alias->parent || $alias->parent->owner() !== $owner) {
                continue;
            }
            if (!$alias->hasClosure()) {
                // loading a relation loads the ones before it
                if (!array_any($alias->children, static fn (Alias $child) => $child->isSelected)) {
                    $paths[] = $alias->path();
                }
                continue;
            }
            $collection = $alias->parent->read($alias->association);
            if (null !== $filter = $statement->filter($alias)) {
                if ([] !== array_diff_key($statement->expressions->read($alias->with), [$alias->name => 1]) || $this->readsAround($filter, $alias)) {
                    $context->note("the whole collection \"$alias->association\" is loaded, where the query kept a part of it");
                } else {
                    $collection = Expressions::call('array_filter', $collection, $filter);
                }
            }
            $first = Expressions::closure($owner->variable, $owner->entity, $collection);
            foreach ([] === ($next = $this->loaded($context, $statement, $alias)) ? [[]] : $next as $closures) {
                $loads[] = [$first, ...$closures];
            }
        }
        if ([] !== $paths) {
            $body = 1 === \count($paths) ? $paths[0] : self::list(array_map(static fn (Expr $path) => new ArrayItem($path), $paths));
            array_unshift($loads, [Expressions::closure($owner->variable, $owner->entity, $body)]);
        }

        return $loads;
    }

    /** Whether the filter of a collection reads another alias than the ones of its entities. */
    private function readsAround(Expr $filter, Alias $alias): bool
    {
        for ($around = $alias->parent; null !== $around; $around = $around->parent) {
            if (null !== new \PhpParser\NodeFinder()->findFirst([$filter], static fn (\PhpParser\Node $node) => $node instanceof Expr\Variable && $node->name === $around->owner()->variable)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the condition is on a key, so that the query returns one row at most. */
    private static function isUnique(Statement $statement, AST\SelectStatement $select): bool
    {
        $condition = Expressions::unwrap($select->whereClause?->conditionalExpression);
        foreach ($condition instanceof AST\ConditionalTerm ? $condition->conditionalFactors : [$condition] as $factor) {
            $comparison = Expressions::unwrap($factor);
            if (!$comparison instanceof AST\ComparisonExpression || '=' !== $comparison->operator) {
                continue;
            }
            foreach ([$comparison->leftExpression, $comparison->rightExpression] as $side) {
                $side = Expressions::unwrap($side);
                if ($side instanceof AST\PathExpression && $side->identificationVariable === $statement->root->name && ($statement->isRoot($side) || (null !== $side->field && $statement->root->entity->hasField($side->field) && $statement->root->entity->isUniqueField($side->field)))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function order(Context $context, Expr $query, AST\SelectStatement $select, Statement $statement, Expressions $expressions, bool $isEntity): Expr
    {
        foreach ($select->orderByClause->orderByItems ?? [] as $item) {
            $isDescending = 'DESC' === strtoupper($item->type);
            $node = Expressions::unwrap($item->expression);
            $alias = $node instanceof AST\PathExpression ? $statement->aliases[$node->identificationVariable] ?? null : null;
            if ($isEntity && null !== $alias && $alias->owner() !== $statement->root) {
                if (!$alias->owner()->isSelected) {
                    throw new NotConvertible('the entities are sorted by a joined collection');
                }
                // collections are in the order of their primary key
                if ($isDescending || null === $node->field || !$alias->hasClosure() || !$alias->entity->isIdentifier($node->field)) {
                    $context->note("the collection \"{$alias->owner()->association}\" is no longer sorted by the query: give it an orderBy: in its attribute");
                }
                continue;
            }
            $value = $expressions->value($node);
            if (!$context->isPostgres && !\is_string($node) && $expressions->isNullable($node)) {
                $context->note('null is now sorted after the other values, and no longer before them');
            }
            $query = new Expr\MethodCall($query, $isDescending ? 'orderByDescending' : 'orderBy', [$statement->closure($value)]);
        }

        return $query;
    }

    private static function limit(Expr $query, ?Expr $offset, ?Expr $limit): Expr
    {
        if (null !== $offset && !($offset instanceof Int_ && 0 === $offset->value)) {
            $query = new Expr\MethodCall($query, 'skip', [new Arg(Context::copy($offset))]);
        }

        return null === $limit ? $query : new Expr\MethodCall($query, 'take', [new Arg(Context::copy($limit))]);
    }

    /**
     * The method that runs the query.
     *
     * @param bool $isNullable whether the first value of a row can be null
     */
    private function run(Context $context, Expr $query, ?string $method, bool $isProjection, bool $isUnique, ?Expr $limit, bool $isNullable = false): Expr
    {
        if (!$isProjection && \in_array($method, ['getArrayResult', 'getScalarResult', 'getSingleScalarResult', self::SCALAR_OR_NULL, 'getSingleColumnResult'], true)) {
            throw new NotConvertible("$method() reads an entity as an array");
        }
        if (\in_array($method, ['getOneOrNullResult', 'getSingleResult', 'getSingleScalarResult', self::SCALAR_OR_NULL], true) && !$isUnique && !($limit instanceof Int_ && 1 === $limit->value)) {
            $context->note("first() returns the first of several results, where $method() threw a NonUniqueResultException");
        }

        $none = new Expr\Throw_(new Expr\New_(new Name\FullyQualified(\Doctrine\ORM\NoResultException::class)));
        if ('getSingleScalarResult' === $method && $isNullable) {
            // first() gives null for no row, and for a row whose value is null
            $rows = new Expr\MethodCall(null === $limit ? self::limit($query, null, new Int_(1)) : $query, 'toList');

            return new Expr\ArrayDimFetch(new Expr\Ternary($rows, null, $none), new Int_(0));
        }

        return match ($method) {
            null, 'toIterable' => $query,
            'getResult', 'getArrayResult', 'getScalarResult', 'getSingleColumnResult', 'execute' => new Expr\MethodCall($query, 'toList'),
            'getOneOrNullResult', self::SCALAR_OR_NULL => new Expr\MethodCall($query, 'first'),
            'getSingleResult', 'getSingleScalarResult' => new BinaryOp\Coalesce(new Expr\MethodCall($query, 'first'), $none),
            default => throw new NotConvertible("no equivalent for $method()"),
        };
    }

    // Values

    /** @param list<AST\SelectExpression> $items */
    private function projection(Expressions $expressions, array $items, bool $isSingle): Expr
    {
        $first = $items[0]->expression ?? null;
        if ($first instanceof AST\NewObjectExpression) {
            return 1 === \count($items) ? $this->object($expressions, $first) : throw new NotConvertible('objects and values are selected together');
        }
        if ($isSingle) {
            return $expressions->value($first);
        }
        $values = [];
        $position = 1;
        foreach ($items as $item) {
            $values[] = new ArrayItem($item->expression instanceof AST\NewObjectExpression ? $this->object($expressions, $item->expression) : $expressions->value($item->expression), BuilderHelpers::normalizeValue(self::key($item, $position)));
        }

        return self::list($values);
    }

    /** The key of a value in the arrays of Doctrine. */
    private static function key(AST\SelectExpression $item, int &$position): int|string
    {
        return $item->fieldIdentificationVariable ?? ($item->expression instanceof AST\PathExpression && null !== $item->expression->field ? $item->expression->field : $position++);
    }

    private function object(Expressions $expressions, AST\NewObjectExpression $new): Expr
    {
        $arguments = [];
        foreach ($new->args as $name => $argument) {
            $value = match (true) {
                $argument instanceof AST\NewObjectExpression => $this->object($expressions, $argument),
                $argument instanceof AST\EntityAsDtoArgumentExpression => throw new NotConvertible('an entity is given to the constructor of a selected object'),
                default => $expressions->value($argument),
            };
            $arguments[] = new Arg($value, name: \is_string($name) ? new Identifier($name) : null);
        }

        return new Expr\New_(new Name\FullyQualified(ltrim($new->className, '\\')), $arguments);
    }

    /** @param list<ArrayItem> $items */
    private static function list(array $items): Expr
    {
        return new Expr\Array_($items, ['kind' => Expr\Array_::KIND_SHORT]);
    }

    /** @param list<AST\SelectExpression> $visible */
    private function aggregate(Statement $statement, array $visible, ?string $method, ?Expr $offset): Expr
    {
        if (1 !== \count($visible) || !\in_array($method, ['getSingleScalarResult', self::SCALAR_OR_NULL], true)) {
            throw new NotConvertible('several aggregates, or one read by '.($method ?? 'another method').': use count(), sum(), average(), min() or max(), one query for each');
        }
        if (null !== $offset) {
            throw new NotConvertible('an aggregate with setFirstResult()');
        }

        return $statement->expressions->knowing(static fn (mixed $node) => null === ($aggregate = Expressions::aggregate($node)) ? null : $statement->aggregated($aggregate))->value($visible[0]->expression);
    }

    // Groups

    /**
     * @param list<AST\SelectExpression> $visible
     * @param list<mixed>                $groups
     */
    private function groups(Context $context, Statement $statement, AST\SelectStatement $select, array $visible, array $groups, ?string $method, ?Expr $offset, ?Expr $limit): Expr
    {
        if ([] !== $statement->collections()) {
            throw new NotConvertible('the groups count the rows of a joined collection');
        }
        $names = [];
        foreach ($select->selectClause->selectExpressions as $item) {
            if ($item instanceof AST\SelectExpression && null !== $item->fieldIdentificationVariable) {
                $names[$item->fieldIdentificationVariable] = Expressions::unwrap($item->expression);
            }
        }
        $keys = $this->keys($statement, $groups, $names, [$visible, $select->havingClause, $select->orderByClause]);
        $isSeveral = 1 < \count($keys);
        $first = (string) array_key_first($keys);
        $keyName = $context->variable($isSeveral ? 'key' : $first, 'key');
        $rowsName = $context->variable('rows', 'rows');
        $inGroup = $statement->expressions->knowing(static function (mixed $node) use ($context, $statement, $keys, $isSeveral, $keyName, $rowsName, $names): ?Expr {
            $node = \is_string($node) && isset($names[$node]) ? $names[$node] : $node;
            $name = array_find_key($keys, static fn (mixed $key) => Expressions::isSame($node, $key) || ($node instanceof IdentityFunction && null === $node->fieldMapping && Expressions::isSame($node->pathExpression, $key)));
            if (null !== $name) {
                return $isSeveral ? new Expr\ArrayDimFetch(new Expr\Variable($keyName), new String_($name)) : new Expr\Variable($keyName);
            }
            if (null !== $aggregate = Expressions::aggregate($node)) {
                return self::ofRows($context, $statement, $aggregate, $rowsName);
            }
            if ($node instanceof AST\PathExpression) {
                throw new NotConvertible("\"$node->identificationVariable.$node->field\" is selected, and is not a key of the group");
            }

            return null;
        });
        $result = new Expr\ArrowFunction(['params' => [
            new Param(new Expr\Variable($keyName), type: $isSeveral ? new Identifier('array') : $this->type($statement, $keys[$first])),
            new Param(new Expr\Variable($rowsName), type: new Identifier('array')),
        ], 'expr' => $this->projection($inGroup, $visible, \in_array($method, ['getSingleScalarResult', self::SCALAR_OR_NULL, 'getSingleColumnResult'], true))]);
        // a relation is grouped by its identifier
        $values = array_map($statement->expressions->key(...), $keys);
        $key = $isSeveral ? self::list(array_map(static fn (string $name, Expr $value) => new ArrayItem($value, new String_($name)), array_keys($values), $values)) : $values[$first];
        $query = new Expr\MethodCall($statement->query(), 'groupBy', [$statement->closure($key), new Arg($result)]);

        $rowName = $context->variable('row', 'row');
        $new = $visible[0]->expression ?? null;
        $class = $new instanceof AST\NewObjectExpression ? $new : null;
        $inResult = $statement->expressions->knowing(static function (mixed $node) use ($visible, $names, $rowName, $class): ?Expr {
            $node = \is_string($node) && isset($names[$node]) ? $names[$node] : $node;
            if (null !== $class) {
                foreach ($class->args as $i => $argument) {
                    if (Expressions::isSame($argument, $node)) {
                        return self::promoted($class->className, $i, $rowName);
                    }
                }
            } else {
                $position = 1;
                foreach ($visible as $item) {
                    $name = self::key($item, $position);
                    if (Expressions::isSame($item->expression, $node)) {
                        return new Expr\ArrayDimFetch(new Expr\Variable($rowName), BuilderHelpers::normalizeValue($name));
                    }
                }
            }
            if ($node instanceof AST\PathExpression || null !== Expressions::aggregate($node)) {
                throw new NotConvertible('the groups are filtered or sorted by a value that is not selected');
            }

            return null;
        });
        $onResult = static fn (Expr $body) => [new Arg(new Expr\ArrowFunction(['params' => [new Param(new Expr\Variable($rowName), type: null === $class ? new Identifier('array') : new Name\FullyQualified(ltrim($class->className, '\\')))], 'expr' => $body]))];
        if (null !== $select->havingClause) {
            $query = new Expr\MethodCall($query, 'where', $onResult($inResult->condition($select->havingClause->conditionalExpression)));
        }
        foreach ($select->orderByClause->orderByItems ?? [] as $item) {
            $query = new Expr\MethodCall($query, 'DESC' === strtoupper($item->type) ? 'orderByDescending' : 'orderBy', $onResult($inResult->value($item->expression)));
        }

        return $this->run($context, self::limit($query, $offset, $limit), 'toIterable' === $method ? 'getResult' : $method, true, false, $limit, $inGroup->isNullable($visible[0]->expression ?? null));
    }

    /**
     * The values that make the key of the groups, by name. An entity is grouped by its identifier, which the other values
     * read from it depend on: they are added, since the result closure only receives the key.
     *
     * @param list<mixed>          $groups
     * @param array<string, mixed> $names  the values named in the SELECT
     *
     * @return non-empty-array<string, mixed>
     */
    private function keys(Statement $statement, array $groups, array $names, mixed $read): array
    {
        $nodes = $identified = [];
        foreach ($groups as $group) {
            $group = Expressions::unwrap($group);
            $group = \is_string($group) && isset($names[$group]) ? $names[$group] : $group;
            if (\is_string($group)) {
                $entity = ($statement->aliases[$group] ?? throw new NotConvertible("\"$group\" is not found"))->entity;
                $group = new AST\PathExpression(AST\PathExpression::TYPE_STATE_FIELD, $group, Expressions::identifier($entity));
            }
            if ($group instanceof AST\PathExpression && null !== $group->field && [$group->field] === $statement->aliases[$group->identificationVariable]->entity->getIdentifierFieldNames()) {
                $identified[$group->identificationVariable] = true;
            }
            $nodes[] = $group;
        }
        foreach (self::paths($read) as $path) {
            if (isset($identified[$path->identificationVariable]) && !array_any($nodes, static fn (mixed $node) => Expressions::isSame($node, $path))) {
                $nodes[] = $path;
            }
        }
        $keys = [];
        foreach ($nodes as $node) {
            $isPath = $node instanceof AST\PathExpression && null !== $node->field;
            $name = array_find_key($names, static fn (mixed $named) => Expressions::isSame($named, $node)) ?? ($isPath ? lcfirst(str_replace('.', '', ucwords((string) $node->field, '.'))) : 'key');
            if (isset($keys[$name]) && $isPath) {
                $name = $node->identificationVariable.ucfirst($name);
            }
            for ($unique = $name, $i = 2; isset($keys[$unique]); ++$i) {
                $unique = $name.$i;
            }
            $keys[$unique] = $node;
        }

        return [] === $keys ? throw new NotConvertible('GROUP BY without a value') : $keys;
    }

    /** @return list<AST\PathExpression> the properties read outside of the aggregates and of the subqueries */
    private static function paths(mixed $node): array
    {
        if ($node instanceof AST\PathExpression) {
            return [$node];
        }
        if ($node instanceof AST\Subselect || (!\is_array($node) && !$node instanceof AST\Node) || null !== Expressions::aggregate($node)) {
            return [];
        }

        return array_merge(...array_map(self::paths(...), array_values((array) $node)));
    }

    /** An aggregate, computed by PHP on the rows of a group. */
    private static function ofRows(Context $context, Statement $statement, AST\AggregateExpression $aggregate, string $rows): Expr
    {
        $rows = new Expr\Variable($rows);
        $function = strtoupper($aggregate->functionName);
        $argument = Expressions::unwrap($aggregate->pathExpression);
        if ($aggregate->isDistinct && !\in_array($function, ['MIN', 'MAX'], true) && !$statement->isRoot($argument)) {
            throw new NotConvertible("$function(DISTINCT) in a group");
        }
        $isNullable = $statement->expressions->isNullable($argument);
        if ('COUNT' === $function) {
            return $statement->isRoot($argument) || !$isNullable ? Expressions::call('count', $rows) : throw new NotConvertible('COUNT() of a value that can be null, in a group');
        }
        $column = $argument instanceof AST\PathExpression && $argument->identificationVariable === $statement->root->name ? $argument->field : null;
        $values = null !== $column && !str_contains($column, '.')
            ? Expressions::call('array_column', $rows, new String_($column))
            : Expressions::call('array_map', Expressions::closure($statement->root->variable, $statement->root->entity, $statement->expressions->value($argument)), $rows);

        if ('SUM' === $function && $isNullable) {
            $context->note('the sum of a group without value is 0, and no longer null');
        }

        return match ($function) {
            'SUM' => Expressions::call('array_sum', $values),
            'MIN' => Expressions::call('min', $values),
            'MAX' => Expressions::call('max', $values),
            'AVG' => $isNullable ? throw new NotConvertible('AVG() of a value that can be null, in a group') : new BinaryOp\Div(Expressions::call('array_sum', $values), Expressions::call('count', new Expr\Variable($rows->name))),
            default => throw new NotConvertible("no equivalent for $function()"),
        };
    }

    /** The property that receives an argument of a constructor. */
    private static function promoted(string $class, int|string $argument, string $variable): Expr
    {
        foreach (class_exists($class) ? new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] : [] as $parameter) {
            if ($parameter->isPromoted() && ($parameter->getPosition() === $argument || $parameter->getName() === $argument)) {
                return new Expr\PropertyFetch(new Expr\Variable($variable), $parameter->getName());
            }
        }

        throw new NotConvertible("the groups are filtered or sorted by an argument of $class that is not a promoted property");
    }

    private function type(Statement $statement, mixed $node): Identifier|Name|NullableType|null
    {
        $field = $statement->expressions->field($node);
        $type = self::phpType($field);

        return null !== $type && $statement->expressions->isNullable($node) ? new NullableType($type) : $type;
    }

    private static function phpType(?FieldMapping $field): Identifier|Name|null
    {
        $type = $field->enumType ?? self::TYPES[$field->type ?? ''] ?? null;

        return match (true) {
            null === $type => null,
            \in_array($type, ['string', 'int', 'bool', 'float'], true) => new Identifier($type),
            default => new Name\FullyQualified(ltrim($type, '\\')),
        };
    }
}
