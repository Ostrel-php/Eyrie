<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression as E;
use Eyrie\Expression\Op;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\ColumnType;

/**
 * Expression tree -> SQL fragments (PostgreSQL).
 *
 * A fragment is a list of "parts": static SQL (string) or an instruction rendered at run time
 * from the captured value (Renderer). This lets the SQL be cached while still handling
 * `= NULL` -> `IS NULL` and the conditions made unknown by a null value.
 *
 * SQL conditions have three values, PHP ones two. A condition is translated so that it is true exactly when PHP
 * says true: unknown counts as false in a filter (predicate()), and is turned into false or true where the
 * difference matters, in a value (expression()) and in a negation.
 *
 * Each lambda parameter is a scope: the query closure reads the root table (`t0`), a closure nested in
 * `array_any()` reads a correlated subquery (`s1`, `s2`...). A many-to-one navigation adds a LEFT JOIN
 * whose alias is its path (`"t0.user.country"`): closures compiled separately share it without coordination.
 *
 * @phpstan-import-type ManyToOneRelation from Metadata
 * @phpstan-import-type OneToOneRelation from Metadata
 * @phpstan-import-type OneToManyRelation from Metadata
 * @phpstan-import-type ManyToManyRelation from Metadata
 *
 * @phpstan-type Parts list<string|array<mixed>>
 * @phpstan-type Part string|array{0: 'p', 1: int, 2: 'prefix'|'suffix'|'contains'|'characters'|null}|array{0: 'key', 1: int, 2: class-string}|array{0: 'eq', 1: int, 2: Parts, 3: bool, 4: bool, 5?: class-string}|array{0: 'in', 1: int, 2: Parts, 3: ?class-string, 4: bool}|array{0: 'each', 1: int, 2: 'any'|'all', 3: Parts}|array{0: 'truth', 1: Parts, 2: bool}|array{0: 'choose', 1: int, 2: Parts, 3: Parts}|array{0: 'zone', 1: ?int}|array{0: 'shift', 1: int, 2: Parts}|array{0: 'substring', 1: Parts, 2: array{literal: ?int, slot: ?int}, 3: array{literal: ?int, slot: ?int}|null}
 * @phpstan-type Arg array{0: 'c', 1: int, 2: ?string}|array{0: 'v', 1: int}|array{0: 'k'}
 * @phpstan-type Plan array{shape: 'new'|'array'|'scalar', class: ?class-string, args: array<int|string, Arg>}
 *
 * @internal
 */
final class SqlTranslator
{
    private const array OPERATORS = [
        Op::Eq->name => ' = ', Op::Neq->name => ' <> ', Op::Lt->name => ' < ', Op::Lte->name => ' <= ',
        Op::Gt->name => ' > ', Op::Gte->name => ' >= ', Op::And->name => ' AND ', Op::Or->name => ' OR ',
        Op::Add->name => ' + ', Op::Sub->name => ' - ', Op::Mul->name => ' * ', Op::Div->name => ' / ',
        Op::Mod->name => ' % ', Op::Concat->name => ' || ',
    ];

    private const array FUNCTIONS = [
        'lower' => 'LOWER', 'upper' => 'UPPER', 'abs' => 'ABS', 'sqrt' => 'SQRT',
        'length' => 'CHAR_LENGTH', 'byteLength' => 'OCTET_LENGTH',
    ];

    private const array TRIM = ['trim' => 'BTRIM', 'ltrim' => 'LTRIM', 'rtrim' => 'RTRIM'];

    private const array LIKE = ['startsWith' => 'prefix', 'endsWith' => 'suffix', 'contains' => 'contains'];

    /** @var list<Scope> */
    private array $scopes;

    /** @param Metadata|array<int|string, array{sql: string, type: ?string}> $root the entity received by the closure, or the results() of groupBy() */
    public function __construct(Metadata|array $root)
    {
        $this->scopes = [$root instanceof Metadata ? new Scope($root, 't0') : new Scope(null, 'g', null, $root)];
    }

    /**
     * What the closures after groupBy() can read: the columns `c0` (the key), `c1`... by property or key of the result.
     *
     * @param Plan $plan
     *
     * @return array<int|string, array{sql: string, type: ?string}>
     */
    public static function results(array $plan, ?string $keyType): array
    {
        $names = null;
        if ('new' === $plan['shape']) {
            // an argument is read back from the property that the constructor promotes
            $names = [];
            foreach (new \ReflectionClass($plan['class'] ?? throw new \LogicException('A projection into an object has no class'))->getConstructor()?->getParameters() ?? [] as $i => $parameter) {
                if ($parameter->isPromoted()) {
                    $names[$i] = $names[$parameter->name] = $parameter->name;
                }
            }
        }
        $columns = [];
        foreach ($plan['args'] as $key => $argument) {
            $name = match (true) {
                'scalar' === $plan['shape'] => '',
                null === $names => $key,
                default => $names[$key] ?? null,
            };
            if (null !== $name && 'v' !== $argument[0]) {
                $columns[$name] = 'k' === $argument[0] ? ['sql' => 'g.c0', 'type' => $keyType] : ['sql' => 'g.c'.$argument[1], 'type' => $argument[2]];
            }
        }

        return $columns;
    }

    /** @return list<string> the LEFT JOINs needed by the translated closures, to add to the query */
    public function joins(): array
    {
        return array_values($this->scopes[0]->joins);
    }

    /**
     * The LEFT JOIN of a relation to one entity (many-to-one, one-to-one) from an alias, and the alias of the joined table.
     *
     * @param ManyToOneRelation|OneToOneRelation $relation
     *
     * @return array{0: string, 1: string} alias, SQL
     */
    public static function join(string $alias, Metadata $meta, string $property, array $relation): array
    {
        $target = Metadata::for($relation['target']);
        $joined = '"'.trim($alias, '"').'.'.$property.'"';

        [$theirs, $ours] = 'many-to-one' === $relation['kind']
            ? [$target->idColumn(), $relation['column']]
            : [$target->mappedColumn($relation['mappedBy']), $meta->idColumn()];

        return [$joined, \sprintf('LEFT JOIN "%s" %s ON %s."%s" = %s."%s"', $target->table, $joined, $joined, $theirs, $alias, $ours)];
    }

    /**
     * How the rows of a collection, read from an alias, know their owner: the column holding its primary key,
     * and for a many-to-many relation the join of the link table.
     *
     * @param OneToManyRelation|ManyToManyRelation $relation
     *
     * @return array{0: string, 1: string} column, SQL of the join
     */
    public static function owner(string $alias, array $relation): array
    {
        $target = Metadata::for($relation['target']);
        if ('one-to-many' === $relation['kind']) {
            return [$alias.'."'.$target->mappedColumn($relation['mappedBy']).'"', ''];
        }

        return [
            $alias.'_link."'.$relation['column'].'"',
            \sprintf(' INNER JOIN "%s" %s_link ON %2$s_link."%s" = %2$s."%s"', $relation['table'], $alias, $relation['targetColumn'], $target->idColumn()),
        ];
    }

    /**
     * A filter: the rows where it is unknown (NULL) are left out, as those where it is false.
     *
     * @return Parts
     */
    public function predicate(E\Node $n): array
    {
        return match (true) {
            !self::isCondition($n) => $this->expression($n),
            $n instanceof E\Binary => $this->binary($n),
            $n instanceof E\Not => self::truth($this->predicate($n->operand), $this->unknown($n->operand), true),
            $n instanceof E\Call => $this->call($n),
            $n instanceof E\Subquery => $this->subquery($n),
            $n instanceof E\Each => [['each', $n->slot, $n->function, $this->predicate($n->condition)]],
            default => throw new \LogicException('Not a condition: '.$n::class),
        };
    }

    /**
     * A value: a condition used as a value is true or false, never NULL.
     *
     * @return Parts
     */
    public function expression(E\Node $n): array
    {
        return match (true) {
            self::isCondition($n) => self::truth($this->predicate($n), $this->unknown($n), false),
            $n instanceof E\Member => [$this->column($n)],
            $n instanceof E\Literal => [match (true) {
                null === $n->value => 'NULL',
                \is_bool($n->value) => $n->value ? 'TRUE' : 'FALSE',
                default => (string) $n->value,
            }],
            $n instanceof E\Captured => [['p', $n->slot, null]],
            $n instanceof E\Binary => $this->binary($n),
            $n instanceof E\Conditional && $n->condition instanceof E\Captured => [['choose', $n->condition->slot, $this->expression($n->then), $this->expression($n->else)]],
            $n instanceof E\Conditional => self::merge('CASE WHEN ', $this->predicate($n->condition), ' THEN ', $this->expression($n->then), ' ELSE ', $this->expression($n->else), ' END'),
            $n instanceof E\Call => $this->call($n),
            $n instanceof E\Aggregate => match ($n->function) {
                'count' => ['COUNT(*)'],
                // PHP: the sum of null values is 0
                'sum' => null !== $n->value && $this->nullable($n->value) ? self::merge('COALESCE(SUM(', $this->expression($n->value), '), 0)') : self::merge('SUM(', $this->expression($n->value ?? throw new UntranslatableExpression('A sum needs a value')), ')'),
                default => self::merge(strtoupper($n->function).'(', $this->expression($n->value ?? throw new UntranslatableExpression('An aggregate needs a value')), ')'),
            },
            $n instanceof E\DatabaseFunction => $this->databaseFunction($n),
            $n instanceof E\Subquery => $this->subquery($n),
            $n instanceof E\GroupKey => throw new UntranslatableExpression('The key of a group can only be returned as is in the result of groupBy()'),
            default => throw new UntranslatableExpression('Node not supported here: '.$n::class),
        };
    }

    /**
     * @param int $firstColumn index of the first column of the projection in the row: 1 after the key of a group
     *
     * @return array{parts: Parts, plan: Plan}
     */
    public function select(E\Node $n, int $firstColumn = 0): array
    {
        $items = match (true) {
            $n instanceof E\NewObject => $n->args,
            $n instanceof E\ArrayLiteral => $n->items,
            default => [0 => $n],
        };
        $columns = $plan = [];
        foreach ($items as $key => $item) {
            if ($item instanceof E\Captured) {
                $plan[$key] = ['v', $item->slot]; // local value: no need to go through the database
                continue;
            }
            if ($item instanceof E\GroupKey) {
                $plan[$key] = ['k']; // the key of the group is the first column
                continue;
            }
            $plan[$key] = ['c', $firstColumn + \count($columns), $this->type($item)];
            $columns[] = $this->expression($item);
        }

        $parts = [];
        foreach ($columns as $i => $column) {
            $parts = self::merge($parts, $i > 0 ? ', ' : '', $column);
        }

        return ['parts' => $parts, 'plan' => [
            'shape' => match (true) {
                $n instanceof E\NewObject => 'new', $n instanceof E\ArrayLiteral => 'array', default => 'scalar',
            },
            'class' => $n instanceof E\NewObject ? $n->class : null,
            'args' => $plan,
        ]];
    }

    /**
     * The SET list of a set-based update: `fn(User $u) => ['age' => $u->age + 1]` becomes `"age" = (t0."age" + 1)`.
     *
     * @return Parts
     */
    public function assignments(E\Node $n): array
    {
        if (!$n instanceof E\ArrayLiteral || [] === $n->items) {
            throw new UntranslatableExpression("update() expects an array of new values by property, such as fn(User \$u) => ['age' => \$u->age + 1]");
        }
        $meta = $this->scopes[0]->meta();
        $parts = [];
        foreach ($n->items as $property => $value) {
            if (!\is_string($property)) {
                throw new UntranslatableExpression('update() expects property names as keys');
            }
            if (\in_array($property, $meta->generated, true)) {
                throw new UntranslatableExpression("update() cannot assign {$meta->class}::\${$property}: it is computed by the database");
            }
            if (isset($meta->fields[$property])) {
                $column = $meta->fields[$property]['column'];
            } else {
                $relation = $meta->relation($property);
                $column = 'many-to-one' === $relation['kind'] ? $relation['column'] : throw new UntranslatableExpression("update() cannot assign {$meta->class}::\${$property}: it is not a column of the entity");
                $value = $value instanceof E\Captured ? [['key', $value->slot, $relation['target']]] : $value;
            }
            $parts = self::merge($parts, [] === $parts ? '' : ', ', '"'.$column.'" = ', $value instanceof E\Node ? $this->expression($value) : $value);
        }
        if ([] !== $this->scopes[0]->joins) {
            throw new UntranslatableExpression('update() can only compute new values from the columns of the entity itself');
        }
        if (null !== $meta->version && !isset($n->items[$meta->version])) {
            // the entities loaded before this update are stale
            $column = $meta->fields[$meta->version]['column'];
            $parts = self::merge($parts, \sprintf(', "%s" = t0."%1$s" + 1', $column));
        }

        return $parts;
    }

    /** @return Parts */
    private function binary(E\Binary $n): array
    {
        if (Op::Coalesce === $n->op) {
            return self::merge('COALESCE(', $this->expression($n->left), ', ', $this->expression($n->right), ')');
        }
        if (Op::Div === $n->op) {
            // PHP: 7 / 2 is 3.5; SQL: integer division, 3. Divide as floating point numbers, as PHP does.
            return self::merge('(CAST(', $this->expression($n->left), ' AS DOUBLE PRECISION) / ', $this->expression($n->right), ')');
        }
        if (Op::And === $n->op || Op::Or === $n->op) {
            foreach ([[$n->left, $n->right], [$n->right, $n->left]] as [$local, $other]) {
                if ($local instanceof E\Captured) {
                    // `$search === null || ...`: decided in PHP, where the other side is not evaluated either
                    return [Op::Or === $n->op ? ['choose', $local->slot, ['TRUE'], $this->predicate($other)] : ['choose', $local->slot, $this->predicate($other), ['FALSE']]];
                }
            }

            return self::merge('(', $this->predicate($n->left), self::OPERATORS[$n->op->name], $this->predicate($n->right), ')');
        }
        if (Op::Eq !== $n->op && Op::Neq !== $n->op) {
            return self::merge('(', $this->expression($n->left), self::OPERATORS[$n->op->name], $this->expression($n->right), ')');
        }

        [$left, $right] = self::operands($n);
        $negated = Op::Neq === $n->op;
        if (self::isNull($right)) {
            return self::merge('(', $this->expression($left), $negated ? ' IS NOT NULL)' : ' IS NULL)');
        }
        // PHP: null !== 'x' is true and null === null too; SQL: both are unknown
        if ($right instanceof E\Captured) {
            $entity = $this->related($left);

            return [['eq', $right->slot, $this->expression($left), $negated, $negated && $this->nullable($left), ...(null === $entity ? [] : [$entity])]];
        }
        [$l, $r] = [$this->nullable($left), $this->nullable($right)];
        $operator = match (true) {
            $negated && ($l || $r) => ' IS DISTINCT FROM ',
            $l && $r => ' IS NOT DISTINCT FROM ',
            default => self::OPERATORS[$n->op->name],
        };

        return self::merge('(', $this->expression($left), $operator, $this->expression($right), ')');
    }

    /**
     * The operands of an equality: a null literal or a captured value goes to the right.
     *
     * @return array{E\Node, E\Node}
     */
    private static function operands(E\Binary $n): array
    {
        return self::isNull($n->left) || ($n->left instanceof E\Captured && !$n->right instanceof E\Captured)
            ? [$n->right, $n->left]
            : [$n->left, $n->right];
    }

    /**
     * Resolves a member: joins the relations of its path, and returns where its last property is. The primary key of a
     * related entity (`$o->customer->id`) is the foreign key itself: `column` then names it, and nothing is joined.
     *
     * @return array{alias: string, meta: Metadata, property: string, nullable: bool, column: ?string}
     */
    private function resolve(E\Member $m): array
    {
        $scope = $this->scopes[$m->scope];
        [$meta, $alias] = [$scope->meta(), $scope->alias];
        $nullable = false;
        $last = \count($m->path) - 1;
        $scope->linked = $scope->linked && $m->path === $meta->keys;
        foreach (\array_slice($m->path, 0, $last) as $i => $property) {
            $relation = $this->toOne($meta, $property);
            $target = Metadata::for($relation['target']);
            $nullable = $nullable || $relation['nullable'];
            if ('many-to-one' === $relation['kind'] && $i + 1 === $last && $m->path[$last] === $target->id) {
                return ['alias' => $alias, 'meta' => $target, 'property' => $target->id, 'nullable' => $nullable, 'column' => $relation['column']];
            }
            [$alias, $sql] = self::join($alias, $meta, $property, $relation);
            $scope->joins[$alias] ??= $sql;
            $meta = $target;
        }

        return ['alias' => $alias, 'meta' => $meta, 'property' => $m->path[$last] ?? throw new UntranslatableExpression('An entity cannot be used as a value: use one of its properties'), 'nullable' => $nullable, 'column' => null];
    }

    /** @return array{column: string, type: string, nullable: bool}|null the mapped field of a member, null for a relation */
    private function field(E\Member $m): ?array
    {
        ['meta' => $meta, 'property' => $property, 'nullable' => $nullable] = $this->resolve($m);
        if (!isset($meta->fields[$property])) {
            return null;
        }
        $field = $meta->fields[$property];

        return ['nullable' => $nullable || $field['nullable']] + $field;
    }

    /**
     * The PHP type of a selected value, null when it stays as the database returns it. PostgreSQL computes some values in
     * a wider type than their columns: the sum of BIGINT is a NUMERIC, which PDO returns as a string.
     */
    private function type(E\Node $n): ?string
    {
        if ($n instanceof E\Member) {
            $columns = $this->scopes[$n->scope]->columns;

            return null === $columns ? $this->field($n)['type'] ?? null : Scope::value($columns, $n->path)['type'];
        }
        if ($n instanceof E\Literal) {
            return \is_int($n->value) ? 'int' : (\is_float($n->value) ? 'float' : null);
        }
        if ($n instanceof E\Aggregate) {
            $type = null === $n->value ? 'int' : $this->type($n->value);

            return 'sum' === $n->function && 'int' !== $type && 'float' !== $type ? Converter::NUMBER : $type;
        }
        if ($n instanceof E\Call) {
            return match ($n->function) {
                'length', 'byteLength', 'count', 'days' => 'int',
                'sqrt' => 'float',
                'abs' => $this->type($n->args[0]),
                'position' => Converter::POSITION,
                'modify', 'setTimezone' => \DateTimeImmutable::class,
                default => null,
            };
        }
        if ($n instanceof E\DatabaseFunction) {
            return $n->type;
        }
        if ($n instanceof E\Subquery) {
            $this->scopes[] = new Scope(Metadata::for($n->entity), 's'.\count($this->scopes));
            $type = null === $n->selector ? 'int' : $this->type($n->selector->body);
            array_pop($this->scopes);

            return match ($n->function) {
                'average' => 'float',
                'sum' => \in_array($type, ['int', 'float'], true) ? $type : Converter::NUMBER,
                default => $type,
            };
        }
        if ($n instanceof E\Conditional) {
            $type = $this->type($n->then);

            return $type === $this->type($n->else) ? $type : null;
        }
        if ($n instanceof E\Binary && \in_array($n->op, [Op::Add, Op::Sub, Op::Mul, Op::Mod, Op::Coalesce], true)) {
            $types = [$this->type($n->left), $this->type($n->right)];

            return match (true) {
                $types[0] === $types[1] => $types[0],
                ['float', 'int'] === $types, ['int', 'float'] === $types => Op::Coalesce === $n->op ? null : 'float',
                default => null,
            };
        }

        return null;
    }

    private function column(E\Member $m): string
    {
        $scope = $this->scopes[$m->scope];
        if (null !== $scope->columns) {
            return Scope::value($scope->columns, $m->path)['sql'];
        }
        ['alias' => $alias, 'meta' => $meta, 'property' => $property, 'column' => $column] = $this->resolve($m);
        if (null !== $scope->key && $m->path === $meta->keys) {
            return $scope->key;
        }
        if (isset($meta->fields[$property])) {
            return $alias.'."'.($column ?? $meta->fields[$property]['column']).'"';
        }
        $relation = $meta->relation($property);
        if ('many-to-one' === $relation['kind']) {
            return $alias.'."'.$relation['column'].'"'; // the relation itself: only compared with null
        }
        if ('one-to-one' === $relation['kind']) {
            [$joined, $sql] = self::join($alias, $meta, $property, $relation);
            $scope->joins[$joined] ??= $sql;

            return $joined.'."'.Metadata::for($relation['target'])->keyColumns()[0].'"';
        }

        throw new UntranslatableExpression("{$meta->class}::\${$property} is a collection: use array_any(), array_all() or count()");
    }

    /** @return ManyToOneRelation|OneToOneRelation */
    private function toOne(Metadata $meta, string $property): array
    {
        $relation = $meta->relation($property);
        if ('many-to-one' !== $relation['kind'] && 'one-to-one' !== $relation['kind']) {
            throw new UntranslatableExpression("{$meta->class}::\${$property} is a collection: it cannot be navigated with ->, use array_any(), array_all() or count()");
        }

        return $relation;
    }

    /**
     * `array_any()`, `array_all()` and `count()` on a collection: a subquery correlated to the owner.
     *
     * @return Parts
     */
    private function collection(E\Call $n): array
    {
        $member = $n->args[0] ?? null;
        $lambda = $n->args[1] ?? null;
        if (!$member instanceof E\Member || (null !== $lambda && !$lambda instanceof E\Lambda)) {
            throw new UntranslatableExpression("{$n->function}() expects a collection relation and a closure");
        }
        ['alias' => $owner, 'meta' => $meta, 'property' => $property] = $this->resolve($member);
        $relation = $meta->relation($property);
        if ('one-to-many' !== $relation['kind'] && 'many-to-many' !== $relation['kind']) {
            throw new UntranslatableExpression("{$meta->class}::\${$property} is not a collection");
        }
        $target = Metadata::for($relation['target']);

        $alias = 's'.\count($this->scopes);
        $link = 'many-to-many' === $relation['kind'] ? $relation : null;
        $scope = $this->scopes[] = new Scope($target, $alias, null === $link ? null : $alias.'_link."'.$link['targetColumn'].'"');
        $predicate = null === $lambda ? [] : $this->predicate($lambda->body);
        array_pop($this->scopes);

        [$key, $join] = self::owner($alias, $relation);
        $table = null !== $link && $scope->linked
            ? \sprintf('"%s" %s_link', $link['table'], $alias)
            : \sprintf('"%s" %s%s', $target->table, $alias, $join.implode('', array_map(static fn (string $join) => ' '.$join, $scope->joins)));
        $from = \sprintf('FROM %s WHERE %s = %s."%s"', $table, $key, $owner, $meta->idColumn());

        return match ($n->function) {
            'any' => self::merge('EXISTS (SELECT 1 ', $from, [] === $predicate ? '' : ' AND ', $predicate, ')'),
            // PHP: an element passes only when the closure returns true; NULL (unknown) does not pass either
            'all' => self::merge('NOT EXISTS (SELECT 1 ', $from, ' AND (', $predicate, ') IS NOT TRUE)'),
            default => self::merge('(SELECT COUNT(*) ', $from, ')'),
        };
    }

    /**
     * A query on another entity, correlated by its conditions.
     *
     * @return Parts
     */
    private function subquery(E\Subquery $n): array
    {
        $scope = $this->scopes[] = new Scope(Metadata::for($n->entity), 's'.\count($this->scopes));
        $where = [];
        foreach ($n->conditions as $condition) {
            $where = self::merge($where, [] === $where ? ' WHERE ' : ' AND ', $this->predicate($condition->body));
        }
        $value = null === $n->selector ? [] : $this->expression($n->selector->body);
        array_pop($this->scopes);
        $from = self::merge(\sprintf(' FROM "%s" %s', $scope->meta()->table, $scope->alias), implode('', array_map(static fn (string $join) => ' '.$join, $scope->joins)), $where, ')');

        return match ($n->function) {
            'any' => self::merge('EXISTS (SELECT 1', $from),
            'count' => self::merge('(SELECT COUNT(*)', $from),
            'sum' => self::merge('(SELECT COALESCE(SUM(', $value, '), 0)', $from),
            default => self::merge('(SELECT '.('average' === $n->function ? 'AVG' : strtoupper($n->function)).'(', $value, ')', $from),
        };
    }

    /** @return Parts */
    private function call(E\Call $n): array
    {
        if (\in_array($n->function, ['any', 'all', 'count'], true)) {
            return $this->collection($n);
        }
        if (isset(self::LIKE[$n->function]) || 'in' === $n->function) {
            $value = $n->args[1] ?? null;
            $subject = $this->expression($n->args[0]);
            if ($value instanceof E\Captured) {
                return 'in' === $n->function
                    ? [['in', $value->slot, $subject, $this->related($n->args[0]), $this->nullable($n->args[0])]]
                    : self::merge('(', $subject, ' LIKE ', [['p', $value->slot, self::LIKE[$n->function]]], ')');
            }
            if ('in' === $n->function || null === $value) {
                throw new UntranslatableExpression('The list of in_array() must not depend on the entity');
            }
            // a text computed by the database may hold wildcards: compare it without LIKE
            $text = $this->expression($value);

            return match ($n->function) {
                'startsWith' => self::merge('(LEFT(', $subject, ', CHAR_LENGTH(', $text, ')) = ', $text, ')'),
                'endsWith' => self::merge('(RIGHT(', $subject, ', CHAR_LENGTH(', $text, ')) = ', $text, ')'),
                default => self::merge('(POSITION(', $text, ' IN ', $subject, ') > 0)'),
            };
        }
        if (isset(self::TRIM[$n->function])) {
            $characters = $n->args[1] ?? null;

            // SQL removes the spaces only, PHP the tabs and line breaks too
            return self::merge(self::TRIM[$n->function].'(', $this->expression($n->args[0]), ', ', $characters instanceof E\Captured ? [['p', $characters->slot, 'characters']] : "E' \\n\\r\\t\\x0B'", ')');
        }
        if ('substring' === $n->function) {
            $argument = static fn (?E\Node $node): ?array => match (true) {
                $node instanceof E\Captured => ['literal' => null, 'slot' => $node->slot],
                $node instanceof E\Literal && \is_int($node->value) => ['literal' => $node->value, 'slot' => null],
                null === $node, $node instanceof E\Literal && null === $node->value => null,
                default => throw new UntranslatableExpression('mb_substr() expects integers'),
            };

            return [['substring', $this->expression($n->args[0]), $argument($n->args[1] ?? null) ?? ['literal' => 0, 'slot' => null], $argument($n->args[2] ?? null)]];
        }
        if ('position' === $n->function) {
            $offset = $n->args[2] ?? null;
            $offset = $offset instanceof E\Literal && \is_int($offset->value) ? $offset->value : 0;
            $subject = $this->expression($n->args[0]);

            return self::merge('(NULLIF(POSITION(', $this->expression($n->args[1]), ' IN ', 0 === $offset ? $subject : self::merge('SUBSTRING(', $subject, ' FROM '.($offset + 1).')'), '), 0) - 1', 0 === $offset ? '' : ' + '.$offset, ')');
        }
        if (\in_array($n->function, ['modify', 'setTimezone', 'format', 'days'], true)) {
            return $this->date($n);
        }
        $sql = self::FUNCTIONS[$n->function] ?? throw new UntranslatableExpression("Unknown function: {$n->function}");

        return self::merge($sql.'(', $this->expression($n->args[0]), ')');
    }

    /** @return Parts */
    private function databaseFunction(E\DatabaseFunction $n): array
    {
        $parts = [];
        foreach (preg_split('/\{(\d+)\}/', $n->template, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $text) {
            $parts = self::merge($parts, 0 === $i % 2 ? $text : $this->expression($n->args[(int) $text]));
        }

        return $parts;
    }

    /** @return Parts */
    private function date(E\Call $n): array
    {
        $format = $n->args[1] ?? null;

        return match ($n->function) {
            'format' => self::merge('TO_CHAR(', $this->local($n->args[0])[0], ', \''.str_replace("'", "''", DateFormat::toChar($format instanceof E\Literal && \is_string($format->value) ? $format->value : throw new UntranslatableExpression('The pattern of format() must be a literal'))).'\')'),
            // whole days of the local time, as PHP: 23 or 25 hours count for one day when the time changes
            'days' => self::merge('CAST(ABS(EXTRACT(DAY FROM (', $this->local($n->args[0])[0], ' - ', $this->local($n->args[1])[0], '))) AS INTEGER)'),
            default => $this->instant($n),
        };
    }

    /**
     * The local time of a date, without time zone, and its time zone: the one of PHP, unless setTimezone() gives another.
     *
     * @return array{Parts, Parts}
     */
    private function local(E\Node $n): array
    {
        $argument = $n instanceof E\Call ? $n->args[1] ?? null : null;
        if ($n instanceof E\Call && 'modify' === $n->function && $argument instanceof E\Captured) {
            [$local, $zone] = $this->local($n->args[0]);

            return [[['shift', $argument->slot, $local]], $zone];
        }
        $zone = [['zone', $n instanceof E\Call && 'setTimezone' === $n->function && $argument instanceof E\Captured ? $argument->slot : null]];

        return [
            $n instanceof E\Member && $this->isLocal($n) ? self::merge('CAST(', $this->expression($n), ' AS TIMESTAMP)') : self::merge('(', $this->instant($n), ' AT TIME ZONE ', $zone, ')'),
            $zone,
        ];
    }

    /**
     * A date as an instant, whatever its time zone.
     *
     * @return Parts
     */
    private function instant(E\Node $n): array
    {
        if ($n instanceof E\Call && 'setTimezone' === $n->function) {
            return $this->instant($n->args[0]);
        }
        if ($n instanceof E\Call && 'modify' === $n->function || $n instanceof E\Member && $this->isLocal($n)) {
            [$local, $zone] = $this->local($n);

            return self::merge('(', $local, ' AT TIME ZONE ', $zone, ')');
        }
        $type = $this->type($n);
        if (null !== $type && !is_a($type, \DateTimeInterface::class, true)) {
            throw new UntranslatableExpression('modify(), setTimezone(), format() and diff() are the ones of a date');
        }

        return $n instanceof E\Captured ? self::merge('CAST(', $this->expression($n), ' AS TIMESTAMPTZ)') : $this->expression($n);
    }

    /** Whether the column of a date has no time zone: it then holds the local time of PHP. Its type must be declared. */
    private function isLocal(E\Member $n): bool
    {
        if (null !== $this->scopes[$n->scope]->columns) {
            return false;
        }
        ['meta' => $meta, 'property' => $property] = $this->resolve($n);
        $type = isset($meta->fields[$property]) ? (new \ReflectionProperty($meta->class, $property)->getAttributes(Column::class)[0] ?? null)?->newInstance()->type : null;

        return null !== $type && \in_array(ColumnType::base(ColumnType::normalize($type)), ['timestamp without time zone', 'date'], true);
    }

    /**
     * The entity of a relation used as a value, `$o->customer`: it is compared with entities, by primary key.
     *
     * @return class-string|null
     */
    private function related(E\Node $n): ?string
    {
        if (!$n instanceof E\Member || null !== $this->scopes[$n->scope]->columns) {
            return null;
        }
        ['meta' => $meta, 'property' => $property] = $this->resolve($n);

        return isset($meta->fields[$property]) ? null : $meta->relation($property)['target'];
    }

    private static function isCondition(E\Node $n): bool
    {
        return match (true) {
            $n instanceof E\Not, $n instanceof E\Each => true,
            $n instanceof E\Subquery => 'any' === $n->function,
            $n instanceof E\Binary => \in_array($n->op, [Op::Eq, Op::Neq, Op::Lt, Op::Lte, Op::Gt, Op::Gte, Op::And, Op::Or], true),
            $n instanceof E\Call => isset(self::LIKE[$n->function]) || \in_array($n->function, ['in', 'any', 'all'], true),
            default => false,
        };
    }

    /** Whether the SQL of a condition can be unknown (NULL), as `NULL = 'ada'`, because of a column. */
    private function unknown(E\Node $n): bool
    {
        if (!self::isCondition($n)) {
            return $this->nullable($n);
        }
        if ($n instanceof E\Binary) {
            if (Op::And === $n->op || Op::Or === $n->op) {
                return $this->unknown($n->left) || $this->unknown($n->right);
            }
            if (Op::Eq !== $n->op && Op::Neq !== $n->op) {
                return $this->nullable($n->left) || $this->nullable($n->right);
            }
            [$left, $right] = self::operands($n);

            // `!==`, `=== null` and the comparison of two nullable columns are translated to conditions that are never unknown
            return Op::Eq === $n->op && !self::isNull($right) && $this->nullable($left) !== $this->nullable($right);
        }
        if ($n instanceof E\Each) {
            return $this->unknown($n->condition);
        }

        return $n instanceof E\Call && !\in_array($n->function, ['any', 'all'], true)
            && ($this->nullable($n->args[0]) || (isset($n->args[1]) && $this->nullable($n->args[1])));
    }

    /** Whether the SQL of a value can be NULL because of a column. The captured values are checked by Renderer. */
    public function nullable(E\Node $n): bool
    {
        return match (true) {
            self::isCondition($n) => false,
            $n instanceof E\Literal => null === $n->value,
            $n instanceof E\Member => $this->nullableMember($n),
            $n instanceof E\Binary => Op::Coalesce === $n->op
                ? ($n->left instanceof E\Captured || $this->nullable($n->left)) && ($n->right instanceof E\Captured || $this->nullable($n->right))
                : $this->nullable($n->left) || $this->nullable($n->right),
            $n instanceof E\Conditional => $n->then instanceof E\Captured || $n->else instanceof E\Captured || $this->nullable($n->then) || $this->nullable($n->else),
            $n instanceof E\Call => match ($n->function) {
                'count' => false,
                'position' => true,
                'days' => $this->nullable($n->args[0]) || $this->nullable($n->args[1]),
                default => $this->nullable($n->args[0]),
            },
            $n instanceof E\Aggregate => null !== $n->value && $this->nullable($n->value),
            $n instanceof E\Subquery => \in_array($n->function, ['average', 'min', 'max'], true),
            // most functions of PostgreSQL return NULL for a NULL argument
            $n instanceof E\DatabaseFunction => $n->nullable || array_any($n->args, $this->nullable(...)),
            default => false,
        };
    }

    private function nullableMember(E\Member $n): bool
    {
        if (null !== $this->scopes[$n->scope]->columns) {
            return true; // unknown: the SQL is right in both cases
        }
        $field = $this->field($n);
        if (null !== $field) {
            return $field['nullable'];
        }
        ['meta' => $meta, 'property' => $property, 'nullable' => $nullable] = $this->resolve($n);
        $relation = $meta->relation($property);

        return $nullable || ($relation['nullable'] ?? false);
    }

    /**
     * A condition as true or false, or its negation. `IS TRUE` is only used when the condition can be unknown:
     * PostgreSQL cannot serve it from an index.
     *
     * @param Parts $condition
     *
     * @return Parts
     */
    private static function truth(array $condition, bool $unknown, bool $negated): array
    {
        return match (true) {
            $unknown => self::merge('(', $condition, $negated ? ' IS NOT TRUE)' : ' IS TRUE)'),
            [] !== array_filter($condition, \is_array(...)) => [['truth', $condition, $negated]], // depends on the captured values
            default => $negated ? self::merge('NOT (', $condition, ')') : $condition,
        };
    }

    private static function isNull(E\Node $n): bool
    {
        return $n instanceof E\Literal && null === $n->value;
    }

    /**
     * Concatenates parts, merging adjacent strings (less work when rendering).
     *
     * @param string|Parts ...$chunks
     *
     * @return Parts
     */
    public static function merge(string|array ...$chunks): array
    {
        $out = [];
        foreach ($chunks as $chunk) {
            foreach (\is_string($chunk) ? [$chunk] : $chunk as $part) {
                if (\is_string($part) && [] !== $out && \is_string($out[array_key_last($out)])) {
                    $out[array_key_last($out)] .= $part;
                } elseif ('' !== $part) {
                    $out[] = $part;
                }
            }
        }

        return $out;
    }
}
