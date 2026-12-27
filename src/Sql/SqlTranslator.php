<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression as E;
use Eyrie\Expression\Op;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\ColumnType;

/**
 * Expression tree -> SQL fragments (PostgreSQL; SqliteTranslator replaces what SQLite writes in another way).
 *
 * A fragment is a list of "parts": static SQL (string) or an instruction rendered at run time
 * from the captured value (Renderer). This lets the SQL be cached while still handling
 * `= NULL` -> `IS NULL` and the conditions made unknown by a null value.
 *
 * SQL conditions have three values, PHP ones two. A condition is translated so that it is true exactly when PHP
 * says true: unknown counts as false in a filter (predicate()), and is turned into false or true where the
 * difference matters, in a value (expression()) and in a negation.
 *
 * Several values make a single one in PHP when they are the properties of a value object, or the primary key of an entity:
 * several() gives their columns, and Source tells where the captured ones come from.
 *
 * Each lambda parameter is a scope: the query closure reads the root table (`t0`), a closure nested in
 * `array_any()` reads a correlated subquery (`s1`, `s2`...). A many-to-one navigation adds a LEFT JOIN
 * whose alias is its path (`"t0.user.country"`): closures compiled separately share it without coordination.
 *
 * @phpstan-import-type ManyToOneRelation from Metadata
 * @phpstan-import-type OneToOneRelation from Metadata
 * @phpstan-import-type OneToManyRelation from Metadata
 * @phpstan-import-type ManyToManyRelation from Metadata
 * @phpstan-import-type Field from Metadata
 *
 * @phpstan-type Parts list<string|array<mixed>>
 * @phpstan-type Source array{0: 'entity', 1: class-string, 2?: null}|array{0: 'object', 1: class-string, 2: string}
 * @phpstan-type Several array{columns: array<string, array{sql: string, nullable: bool}>, null: string, source: Source}
 * @phpstan-type Part string|array{0: 'p', 1: int, 2: 'prefix'|'suffix'|'contains'|'characters'|'text'|'concat'|'duration'|'months'|'days'|'seconds'|'trim'|'ltrim'|'rtrim'|null, 3?: ?string}|array{0: 'part', 1: int, 2: Source, 3: int}|array{0: 'several', 1: int, 2: list<array{sql: string, nullable: bool}>, 3: string, 4: bool, 5: Source}|array{0: 'tuples', 1: int, 2: list<string>, 3: list<string>, 4: class-string, 5: string}|array{0: 'eq', 1: int, 2: Parts, 3: bool, 4: bool, 5: ?class-string, 6: ?string}|array{0: 'in', 1: int, 2: Parts, 3: ?class-string, 4: bool, 5: ?string}|array{0: 'each', 1: int, 2: 'any'|'all', 3: Parts}|array{0: 'truth', 1: Parts, 2: bool}|array{0: 'choose', 1: int, 2: Parts, 3: Parts}|array{0: 'zone', 1: ?int}|array{0: 'tenant', 1: string, 2: class-string}|array{0: 'filter', 1: string, 2: class-string, 3: string, 4: ?string}|array{0: 'filtered', 1: string, 2: class-string, 3: Parts, 4: Parts}|array{0: 'where', 1: Parts}|array{0: 'shift', 1: int, 2: Parts}|array{0: 'substring', 1: Parts, 2: array{literal: ?int, slot: ?int}, 3: array{literal: ?int, slot: ?int}|null}
 * @phpstan-type Arg array{0: 'c', 1: int, 2: ?string}|array{0: 'o', 1: int, 2: class-string, 3: string, 4: bool}|array{0: 'v', 1: int}|array{0: 'k', 1: string|int|null}
 * @phpstan-type Plan array{shape: 'new'|'array'|'scalar', class: ?class-string, args: array<int|string, Arg>}
 *
 * @internal
 */
class SqlTranslator
{
    private const array OPERATORS = [
        Op::Eq->name => ' = ', Op::Neq->name => ' <> ', Op::Lt->name => ' < ', Op::Lte->name => ' <= ',
        Op::Gt->name => ' > ', Op::Gte->name => ' >= ', Op::And->name => ' AND ', Op::Or->name => ' OR ',
        Op::Add->name => ' + ', Op::Sub->name => ' - ', Op::Mul->name => ' * ', Op::Div->name => ' / ',
        Op::Mod->name => ' % ', Op::Concat->name => ' || ',
    ];

    protected const string DOUBLE = 'DOUBLE PRECISION';

    private const array FUNCTIONS = [
        'lower' => 'LOWER', 'asciiLower' => 'LOWER', 'upper' => 'UPPER', 'asciiUpper' => 'UPPER', 'abs' => 'ABS', 'sqrt' => 'SQRT',
        'length' => 'CHAR_LENGTH', 'byteLength' => 'OCTET_LENGTH',
    ];

    private const string OF_LISTS = 'A list is only filtered, added up or changed in the closure of a document (Eyrie\Document): use a query on the entities of the collection';
    private const array TRIM = ['trim' => 'BTRIM', 'ltrim' => 'LTRIM', 'rtrim' => 'RTRIM'];

    private const array LIKE = ['startsWith' => 'prefix', 'endsWith' => 'suffix', 'contains' => 'contains'];

    /** @var list<Scope> */
    private array $scopes;
    /** @var array<class-string, true> the entities read through a join or a subquery */
    private array $reached = [];
    /** @var array<class-string, true> the ones read by a query on another entity */
    private array $inner = [];

    /**
     * @param Metadata|array<int|string, array{sql: string, type: ?string}> $root    the entity received by the closure, or the results() of groupBy()
     * @param string                                                        $alias   the alias of the entity
     * @param bool                                                          $filters whether the joins and subqueries get the conditions of the filters: not in the condition of a filter itself
     */
    public function __construct(Metadata|array $root, string $alias = 't0', private readonly bool $filters = true)
    {
        $this->scopes = [$root instanceof Metadata ? new Scope($root, $alias) : new Scope(null, 'g', null, $root)];
    }

    /**
     * The plan of the results of a groupBy(), whose rows hold the columns of the key, then the ones of the result.
     *
     * @param Plan $plan
     * @param Plan $key
     *
     * @return Plan
     */
    public static function grouped(array $plan, array $key): array
    {
        if ('new' === $key['shape'] || [] === $key['args']) {
            throw new UntranslatableExpression('The key of groupBy() is a value, or an array of values');
        }
        $columns = [];
        foreach ($key['args'] as $name => $value) {
            $columns['array' === $key['shape'] ? $name : ''] = match ($value[0]) {
                'c' => $value,
                'o' => throw new UntranslatableExpression('A value object of several columns cannot be the key of groupBy(): use its properties'),
                default => throw new UntranslatableExpression('The key of groupBy() must be read from the entity'),
            };
        }
        foreach ($plan['args'] as $name => $value) {
            $plan['args'][$name] = match ($value[0]) {
                'k' => $columns[$value[1] ?? ''] ?? throw new UntranslatableExpression(match (true) {
                    null === $value[1] => 'The key of the group is an array: return its values, such as $key['.var_export(array_key_first($columns), true).']', 'array' === $key['shape'] => 'The key of the group has no value '.var_export($value[1], true), default => 'The key of the group is a single value, and not an array',
                }),
                'c' => ['c', $value[1] + \count($columns), $value[2]],
                'o' => throw new UntranslatableExpression('A value object of several columns cannot be aggregated: use one of its properties'),
                'v' => $value,
            };
        }

        return $plan;
    }

    /**
     * What the closures after groupBy() can read: the columns `c0`, `c1`... by property or key of the result.
     *
     * @param Plan $plan
     *
     * @return array<int|string, array{sql: string, type: ?string}>
     */
    public static function results(array $plan): array
    {
        $names = null;
        if ('new' === $plan['shape']) {
            // an argument is read back from the property that the constructor promotes
            $names = [];
            foreach (new \ReflectionClass($plan['class'] ?? throw new LogicException('A projection into an object has no class'))->getConstructor()?->getParameters() ?? [] as $i => $parameter) {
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
            if (null !== $name && 'c' === $argument[0]) {
                $columns[$name] = ['sql' => 'g.c'.$argument[1], 'type' => null === $argument[2] ? null : Converter::phpType($argument[2])];
            }
        }

        return $columns;
    }

    /** @return list<class-string> the entities read through a join or a subquery */
    public function reached(): array
    {
        return array_keys($this->reached);
    }

    /** @return list<class-string> the ones of reached() that a query on another entity reads */
    public function inner(): array
    {
        return array_keys($this->inner);
    }

    /** @return array<string, class-string> the entity of each join of joins(), by its SQL: see Query, which adds the tenant to it */
    public function joined(): array
    {
        return array_combine($this->scopes[0]->joins, $this->scopes[0]->joined);
    }

    /** @return list<string> the ones of joins() whose relation cannot be null: the filters of their entity hide the row that reads them */
    public function required(): array
    {
        return array_values(array_intersect_key($this->scopes[0]->joins, $this->scopes[0]->required));
    }

    /** @param ManyToOneRelation|OneToOneRelation $relation */
    private function addJoin(Scope $scope, string $alias, string $sql, array $relation): void
    {
        $scope->joins[$alias] = $sql;
        $scope->joined[$alias] = $relation['target'];
        $this->reached[$relation['target']] = true;
        if (!$relation['nullable']) {
            $scope->required[$alias] = true;
        }
    }

    /**
     * The conditions of #[SoftDelete] and #[Tenant] on the rows of an entity read from an alias.
     *
     * @param bool|null $deleted false: the rows not deleted, true: the deleted ones, null: both
     *
     * @return Parts
     */
    public static function hidden(Metadata $meta, string $alias, ?bool $deleted = false): array
    {
        $conditions = [];
        $column = $meta->softDeleteColumn();
        if (null !== $column && null !== $deleted) {
            $conditions[] = "$alias.\"$column\" IS ".($deleted ? 'NOT NULL' : 'NULL');
        }
        $tenant = $meta->tenantColumn();
        if (null !== $tenant) {
            $conditions[] = ['tenant', "$alias.\"$tenant\"", $meta->class];
        }
        $parts = [];
        foreach ($conditions as $i => $condition) {
            $parts = self::merge($parts, 0 === $i ? '' : ' AND ', [$condition]);
        }

        return $parts;
    }

    /** @return list<string> the LEFT JOINs needed by the translated closures, to add to the query */
    public function joins(): array
    {
        return array_values($this->scopes[0]->joins);
    }

    /**
     * The joins of a subquery, each with the conditions of the tenant and of the filters of its entity.
     *
     * @return array{0: Parts, 1: Parts} the joins, and the conditions to add to the WHERE clause
     */
    private function subqueryJoins(Scope $scope): array
    {
        $joins = $where = [];
        foreach ($scope->joins as $alias => $sql) {
            $class = $scope->joined[$alias];
            $required = isset($scope->required[$alias]);
            $tenant = Metadata::for($class)->tenantColumn();
            $joins = self::merge($joins, ' '.$sql, null === $tenant ? [] : [' AND ', ['tenant', "$alias.\"$tenant\"", $class]]);
            if ($this->filters) {
                $filter = self::filter($alias, $class, ' AND ', $required);
                $required ? $where[] = $filter : $joins[] = $filter;
            }
        }

        return [$joins, $where];
    }

    /**
     * The conditions of the filters of an entity read from an alias, rendered at run time. For a join of a relation that
     * cannot be null, they go to the WHERE clause, so that a hidden entity hides the row instead of reading as null.
     *
     * @param class-string $class
     *
     * @return array{0: 'filter', 1: string, 2: class-string, 3: string, 4: ?string}
     */
    public static function filter(string $alias, string $class, string $glue, bool $required = false): array
    {
        return ['filter', $alias, $class, $glue, $required ? self::names($alias, Metadata::for($class)->keyColumns())[0].' IS NULL' : null];
    }

    /** The alias of the table of a LEFT JOIN written by join(). */
    public static function joinAlias(string $join): string
    {
        return 1 === preg_match('/^LEFT JOIN "[^"]+" ("[^"]+") ON /', $join, $match) ? $match[1] : throw new LogicException('Not a join of a relation: '.$join);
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
            ? [$target->keyColumns(), $meta->columns($property)]
            : [$target->columns($relation['mappedBy']), $meta->keyColumns()];

        return [$joined, \sprintf('LEFT JOIN "%s" %s ON %s', $target->table, $joined, self::pairs(self::names($joined, $theirs), self::names($alias, $ours)))];
    }

    /**
     * @param array<int|string, string> $columns
     *
     * @return list<string>
     */
    public static function names(string $alias, array $columns): array
    {
        return array_map(static fn (string $column) => "$alias.\"$column\"", array_values($columns));
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function pairs(array $left, array $right): string
    {
        return implode(' AND ', array_map(static fn (string $l, string $r) => "$l = $r", $left, $right));
    }

    /** @return list<string> the types of the columns of a primary key */
    public static function keyTypes(Metadata $meta): array
    {
        return array_map(static fn (array $field) => null === $field['sqlType'] ? ColumnType::of($field['type'])[0] ?? 'text' : ColumnType::normalize($field['sqlType']), array_values($meta->keyFields()));
    }

    /**
     * How the rows of a collection, read from an alias, know their owner: the columns holding its primary key,
     * and for a many-to-many relation the join of the link table.
     *
     * @param OneToManyRelation|ManyToManyRelation $relation
     *
     * @return array{0: list<string>, 1: string} columns, SQL of the join
     */
    public static function owner(string $alias, array $relation): array
    {
        $target = Metadata::for($relation['target']);
        if ('one-to-many' === $relation['kind']) {
            return [self::names($alias, $target->columns($relation['mappedBy'])), ''];
        }

        return [
            [$alias.'_link."'.$relation['column'].'"'],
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
            default => throw new LogicException('Not a condition: '.$n::class),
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
            $n instanceof E\NewObject => throw new UntranslatableExpression('new is only translated as the result of select(), or as the new value of a value object in update()'),
            $n instanceof E\GroupKey => throw new UntranslatableExpression('The key of a group can only be returned as is in the result of groupBy()'),
            $n instanceof E\ListLiteral => throw new UntranslatableExpression(self::OF_LISTS),
            default => throw new UntranslatableExpression('Node not supported here: '.$n::class),
        };
    }

    /**
     * @return array{parts: Parts, plan: Plan}
     */
    public function select(E\Node $n): array
    {
        $items = match (true) {
            $n instanceof E\NewObject => $n->args,
            $n instanceof E\ArrayLiteral => $n->items,
            default => [0 => $n],
        };
        $columns = $plan = [];
        foreach ($items as $key => $item) {
            $several = $this->several($item);
            if (null !== $several && 'object' === $several['source'][0]) {
                $plan[$key] = ['o', \count($columns), $several['source'][1], $several['source'][2], !\in_array(false, array_column($several['columns'], 'nullable'), true)];
                array_push($columns, ...array_map(static fn (string $sql) => [$sql], array_column($several['columns'], 'sql')));
                continue;
            }
            if ($item instanceof E\Captured) {
                $plan[$key] = ['v', $item->slot]; // local value: no need to go through the database
                continue;
            }
            if ($item instanceof E\GroupKey) {
                $plan[$key] = ['k', $item->name];
                continue;
            }
            $plan[$key] = ['c', \count($columns), $this->read($item)];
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

    /** The type that reads a selected value: see Dialect::type(). */
    protected function read(E\Node $n): ?string
    {
        return $this->type($n);
    }

    /**
     * The changes of a set-based update: `fn(User $u) => ['age' => $u->age + 1]` becomes ` SET "age" = (t0."age" + 1)`.
     *
     * @return Parts
     */
    public function assignments(E\Node $n): array
    {
        if (!$n instanceof E\ArrayLiteral || [] === $n->items) {
            throw new UntranslatableExpression("update() expects an array of new values by property, such as fn(User \$u) => ['age' => \$u->age + 1]");
        }
        $meta = $this->scopes[0]->meta();
        $values = [];
        foreach ($n->items as $property => $value) {
            if (!\is_string($property)) {
                throw new UntranslatableExpression('update() expects property names as keys');
            }
            if (\in_array($property, $meta->generated, true)) {
                throw new UntranslatableExpression("update() cannot assign {$meta->class}::\${$property}: it is computed by the database");
            }
            if (!isset($meta->fields[$property]) && !isset($meta->objects[$property]) && 'many-to-one' !== $meta->relation($property)['kind']) {
                throw new UntranslatableExpression("update() cannot assign {$meta->class}::\${$property}: it is not a column of the entity");
            }
            array_push($values, ...$this->assignment($meta, $property, $value));
        }
        if ([] !== $this->scopes[0]->joins) {
            throw new UntranslatableExpression('update() can only compute new values from the columns of the entity itself');
        }
        if (null !== $meta->version && !isset($n->items[$meta->version])) {
            // the entities loaded before this update are stale
            $column = $meta->fields[$meta->version]['column'];
            $values[] = [$column, ["t0.\"$column\" + 1"]];
        }

        return $this->set($meta, $values);
    }

    /**
     * @param list<array{string, Parts}> $values the new ones by column
     *
     * @return Parts
     */
    protected function set(Metadata $meta, array $values): array
    {
        $parts = [];
        foreach ($values as [$column, $value]) {
            $parts = self::merge($parts, [] === $parts ? ' SET ' : ', ', "\"$column\" = ", $value);
        }

        return $parts;
    }

    /**
     * The new value of a property, column by column.
     *
     * @return list<array{string, Parts}>
     */
    private function assignment(Metadata $meta, string $path, E\Node $value): array
    {
        if (isset($meta->objects[$path]) && $value instanceof E\NewObject) {
            return $this->newValue($meta, $path, $value);
        }
        $columns = $meta->columns($path);
        $several = $this->several($value);
        if (null !== $several && array_keys($several['columns']) !== array_keys($columns)) {
            throw new UntranslatableExpression("update() cannot give this value to {$meta->class}::\$$path: it has other columns");
        }
        $source = isset($meta->objects[$path]) ? ['object', $meta->class, $path] : (isset($meta->relations[$path]) ? ['entity', $meta->relations[$path]['target']] : null);
        if (null === $several && null !== $source && !$value instanceof E\Captured && !self::isNull($value) && (1 < \count($columns) || 'object' === $source[0])) {
            throw new UntranslatableExpression("update() needs an object for {$meta->class}::\$$path, or the same property of the entity");
        }
        $values = [];
        foreach (array_keys($columns) as $i => $column) {
            $values[] = [$columns[$column], match (true) {
                null !== $several => [$several['columns'][$column]['sql']],
                $value instanceof E\Captured && null !== $source => [['part', $value->slot, $source, $i]],
                default => $this->assigned($value, $meta->fields[$path]['sqlType'] ?? null),
            }];
        }

        return $values;
    }

    /**
     * A new value for a column.
     *
     * @param string|null $sqlType the one given by #[Column]
     *
     * @return Parts
     */
    protected function assigned(E\Node $value, ?string $sqlType): array
    {
        return $value instanceof E\Captured ? self::captured($value, self::zoneless($sqlType)) : $this->expression($value);
    }

    /**
     * `new Money($o->total->amount * 2, $o->total->currency)`: the parameters of the constructor are the properties with
     * the same names.
     *
     * @return list<array{string, Parts}>
     */
    private function newValue(Metadata $meta, string $path, E\NewObject $value): array
    {
        ['class' => $class, 'properties' => $properties] = $meta->objects[$path];
        $arguments = [];
        foreach ($value->class === $class ? new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] : [] as $i => $parameter) {
            $argument = $value->args[$i] ?? $value->args[$parameter->name] ?? null;
            if (null !== $argument) {
                $arguments[$parameter->name] = $argument;
            }
        }
        if (\count($arguments) !== \count($value->args) || [] !== array_diff($properties, array_keys($arguments)) || [] !== array_diff(array_keys($arguments), $properties)) {
            throw new UntranslatableExpression(\sprintf('update() needs new %s() with every argument, and parameters that have the names of its properties: %s', new \ReflectionClass($class)->getShortName(), implode(', ', $properties)));
        }

        return array_merge(...array_map(fn (string $property) => $this->assignment($meta, $path.'.'.$property, $arguments[$property]), $properties));
    }

    /** @return Parts */
    private function binary(E\Binary $n): array
    {
        if (Op::Coalesce === $n->op) {
            [$left, $right] = $this->comparable($n->left, $n->right);

            return self::merge('COALESCE(', $left, ', ', $right, ')');
        }
        if (Op::Div === $n->op) {
            // PHP: 7 / 2 is 3.5; SQL: integer division, 3. Divide as floating point numbers, as PHP does.
            return self::merge('(CAST(', $this->expression($n->left), ' AS '.static::DOUBLE.') / ', $this->expression($n->right), ')');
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
        if (Op::Concat === $n->op) {
            return self::merge('(', $this->concat($n->left), self::OPERATORS[$n->op->name], $this->concat($n->right), ')');
        }
        if (Op::Eq !== $n->op && Op::Neq !== $n->op) {
            [$left, $right] = $this->comparable($n->left, $n->right);

            return self::merge('(', $left, self::OPERATORS[$n->op->name], $right, ')');
        }

        [$left, $right] = self::operands($n);
        $negated = Op::Neq === $n->op;
        $several = $this->several($left) ?? $this->several($right);
        if (null !== $several) {
            return $this->compareSeveral($several, $this->several($right) ?? $right, $negated);
        }
        if (self::isNull($right)) {
            return self::merge('(', $this->expression($left), $negated ? ' IS NOT NULL)' : ' IS NULL)');
        }
        // PHP: null !== 'x' is true and null === null too; SQL: both are unknown
        if ($right instanceof E\Captured) {
            return [['eq', $right->slot, $this->expression($left), $negated, $negated && $this->nullable($left), $this->related($left), $this->hint($left)]];
        }
        [$l, $r] = [$this->nullable($left), $this->nullable($right)];
        [$left, $right] = $this->comparable($left, $right);

        return $negated && ($l || $r) || $l && $r ? $this->same($left, $right, $negated) : self::merge('(', $left, self::OPERATORS[$n->op->name], $right, ')');
    }

    /**
     * Whether two values are the same, where null is a value.
     *
     * @param string|Parts $left
     * @param string|Parts $right
     *
     * @return Parts
     */
    protected function same(string|array $left, string|array $right, bool $negated): array
    {
        return self::merge('(', $left, $negated ? ' IS DISTINCT FROM ' : ' IS NOT DISTINCT FROM ', $right, ')');
    }

    /**
     * Two values that are compared: a captured date is written as the column of the other side stores it.
     *
     * @return array{Parts, Parts}
     */
    protected function comparable(E\Node $left, E\Node $right): array
    {
        return [
            $left instanceof E\Captured ? self::captured($left, $this->hint($right)) : $this->expression($left),
            $right instanceof E\Captured ? self::captured($right, $this->hint($left)) : $this->expression($right),
        ];
    }

    /** @return Parts */
    private static function captured(E\Captured $value, ?string $sqlType): array
    {
        return [null === $sqlType ? ['p', $value->slot, null] : ['p', $value->slot, null, $sqlType]];
    }

    /**
     * One side of a concatenation.
     *
     * @return Parts
     */
    protected function concat(E\Node $n): array
    {
        return $this->expression($n);
    }

    /**
     * A value object or a relation to a composite key, compared as `==` does in PHP: property by property.
     *
     * @param Several        $left
     * @param Several|E\Node $right
     *
     * @return Parts
     */
    private function compareSeveral(array $left, array|E\Node $right, bool $negated): array
    {
        if ($right instanceof E\Node && self::isNull($right)) {
            return ['('.$left['null'].($negated ? ' IS NOT NULL)' : ' IS NULL)')];
        }
        if ($right instanceof E\Captured) {
            return [['several', $right->slot, array_values($left['columns']), $left['null'], $negated, $left['source']]];
        }
        if ($right instanceof E\Node || array_keys($left['columns']) !== array_keys($right['columns']) || self::compared($left) !== self::compared($right)) {
            throw new UntranslatableExpression('A value object is compared with one of the same class, and a relation with one to the same entity');
        }
        $conditions = [];
        foreach ($left['columns'] as $path => ['sql' => $sql, 'nullable' => $nullable]) {
            $other = $right['columns'][$path];
            $condition = $nullable || $other['nullable'] ? $this->same($sql, $other['sql'], $negated) : [$sql.($negated ? ' <> ' : ' = ').$other['sql']];
            $conditions = self::merge($conditions, [] === $conditions ? '(' : ($negated ? ' OR ' : ' AND '), $condition);
        }

        return self::merge($conditions, ')');
    }

    /**
     * The class of a value of several columns.
     *
     * @param Several $several
     */
    private static function compared(array $several): string
    {
        $source = $several['source'];

        return 'entity' === $source[0] ? $source[1] : Metadata::for($source[1])->objects[$source[2]]['class'];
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
     * related entity (`$o->customer->id`) is the foreign key itself: `columns` then names it, and nothing is joined. The
     * property of a value object is named by its path.
     *
     * @return array{alias: string, meta: Metadata, property: string, nullable: bool, columns: ?array<string, string>}
     */
    private function resolve(E\Member $m): array
    {
        $scope = $this->scopes[$m->scope];
        [$meta, $alias] = [$scope->meta(), $scope->alias];
        $nullable = false;
        $last = \count($m->path) - 1;
        $scope->linked = $scope->linked && $m->path === $meta->keys;
        $object = '';
        foreach (\array_slice($m->path, 0, $last) as $i => $property) {
            $property = $object.$property;
            if (isset($meta->objects[$property])) {
                $object = $property.'.';
                continue;
            }
            $relation = $this->toOne($meta, $property);
            $nullable = $nullable || $relation['nullable'];
            $rest = \array_slice($m->path, $i + 1);
            $columns = 'many-to-one' === $relation['kind'] ? self::keyPart(implode('.', $rest), $meta->columns($property)) : [];
            if ([] !== $columns) {
                foreach ([$property, ...\array_slice($rest, 0, -1)] as $step) {
                    $meta = Metadata::for($meta->relation($step)['target']);
                }

                return ['alias' => $alias, 'meta' => $meta, 'property' => $m->path[$last], 'nullable' => $nullable, 'columns' => $columns];
            }
            [$alias, $sql] = self::join($alias, $meta, $property, $relation);
            $this->addJoin($scope, $alias, $sql, $relation);
            $meta = Metadata::for($relation['target']);
        }

        return ['alias' => $alias, 'meta' => $meta, 'property' => $object.($m->path[$last] ?? throw new UntranslatableExpression('An entity cannot be used as a value: use one of its properties')), 'nullable' => $nullable, 'columns' => null];
    }

    /**
     * The columns of a foreign key holding a part of the primary key, by path in this part: `order` is one of `order.id`.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    private static function keyPart(string $path, array $columns): array
    {
        return isset($columns[$path]) ? ['' => $columns[$path]] : Metadata::under($path, $columns);
    }

    /**
     * A value object, or a relation to an entity whose primary key has several columns: null for any other node.
     *
     * @return Several|null
     */
    private function several(E\Node $n): ?array
    {
        if (!$n instanceof E\Member || null !== $this->scopes[$n->scope]->columns || [] === $n->path) {
            return null;
        }
        ['alias' => $alias, 'meta' => $meta, 'property' => $property, 'nullable' => $nullable, 'columns' => $columns] = $this->resolve($n);
        if (isset($meta->objects[$property])) {
            $several = [];
            foreach ($meta->columns($property) as $path => $column) {
                $several[$path] = ['sql' => "$alias.\"$column\"", 'nullable' => $nullable || $meta->fields["$property.$path"]['nullable']];
            }

            return ['columns' => $several, 'null' => "$alias.\"".([] === $meta->objects[$property]['required'] ? array_values($meta->keyColumns())[0] : $meta->nullColumn($property)).'"', 'source' => ['object', $meta->class, $property]];
        }
        $relation = $meta->relations[$property] ?? null;
        if (null === $relation || !\in_array($relation['kind'], ['many-to-one', 'one-to-one'], true) || 2 > \count(Metadata::for($relation['target'])->keyFields())) {
            return null;
        }
        $null = null;
        if ('one-to-one' === $relation['kind']) {
            [$joined, $sql] = self::join($alias, $meta, $property, $relation);
            $this->addJoin($this->scopes[$n->scope], $joined, $sql, $relation);
            $alias = $joined;
            $columns = Metadata::for($relation['target'])->keyColumns();
        } elseif (null === $columns) {
            $columns = $meta->columns($property);
            $null = $meta->nullColumn($property);
        }
        $nullable = $nullable || $relation['nullable'];

        return [
            'columns' => array_map(static fn (string $column) => ['sql' => "$alias.\"$column\"", 'nullable' => $nullable], $columns),
            'null' => "$alias.\"".($null ?? array_values($columns)[0]).'"',
            'source' => ['entity', $relation['target']],
        ];
    }

    /** @return Field|null the mapped field of a member, null for a relation or a value object */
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
    protected function type(E\Node $n): ?string
    {
        if (self::isCondition($n)) {
            return 'bool'; // some databases have no boolean
        }
        if ($n instanceof E\Member) {
            $columns = $this->scopes[$n->scope]->columns;

            return null === $columns ? $this->field($n)['type'] ?? null : Scope::value($columns, $n->path)['type'];
        }
        if ($n instanceof E\Literal) {
            return null === $n->value ? null : get_debug_type($n->value);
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
        ['alias' => $alias, 'meta' => $meta, 'property' => $property, 'columns' => $columns] = $this->resolve($m);
        if (null !== $scope->key && $m->path === $meta->keys) {
            return $scope->key;
        }
        if (null !== $this->several($m)) {
            throw new UntranslatableExpression("{$meta->class}::\$".str_replace('.', '->', $property).' has several columns: use one of its properties');
        }
        $kind = isset($meta->fields[$property]) ? 'field' : $meta->relation($property)['kind'];
        if ('one-to-one' === $kind) {
            $relation = $this->toOne($meta, $property);
            [$alias, $sql] = self::join($alias, $meta, $property, $relation);
            $this->addJoin($scope, $alias, $sql, $relation);
            $columns = Metadata::for($relation['target'])->keyColumns();
        } elseif ('field' !== $kind && 'many-to-one' !== $kind) {
            throw new UntranslatableExpression("{$meta->class}::\${$property} is a collection: use array_any(), array_all() or count()");
        }

        return self::names($alias, $columns ?? $meta->columns($property))[0]; // the one of a relation is only compared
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
        $this->reached[$target->class] = true;

        $alias = 's'.\count($this->scopes);
        $link = 'many-to-many' === $relation['kind'] ? $relation : null;
        $scope = $this->scopes[] = new Scope($target, $alias, null === $link ? null : $alias.'_link."'.$link['targetColumn'].'"');
        $predicate = null === $lambda ? [] : $this->predicate($lambda->body);
        array_pop($this->scopes);

        [$key, $join] = self::owner($alias, $relation);
        $native = self::hidden($target, $alias);
        [$joins, $joinsWhere] = $this->subqueryJoins($scope);
        $table = self::merge(\sprintf('"%s" %s%s', $target->table, $alias, $join), $joins);
        if (null !== $link && $scope->linked && [] === $native) {
            // the link table is enough, unless a filter of the entity needs its table
            $linked = \sprintf('"%s" %s_link', $link['table'], $alias);
            $table = $this->filters ? [['filtered', $alias, $target->class, $table, [$linked]]] : [$linked];
        }
        $from = self::merge('FROM ', $table, ' WHERE '.self::pairs($key, self::names($owner, $meta->keyColumns())), [] === $native ? '' : ' AND ', $native, $this->filters ? [self::filter($alias, $target->class, ' AND ')] : [], $joinsWhere);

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
        $around = $this->reached;
        $this->reached = [$scope->meta()->class => true];
        $where = [];
        foreach ($n->conditions as $condition) {
            $where = self::merge($where, [] === $where ? ' WHERE ' : ' AND ', $this->predicate($condition->body));
        }
        $native = self::hidden($scope->meta(), $scope->alias);
        if ([] !== $native) {
            $where = self::merge($where, [] === $where ? ' WHERE ' : ' AND ', $native);
        }
        $value = null === $n->selector ? [] : $this->expression($n->selector->body);
        array_pop($this->scopes);
        $this->inner += $this->reached;
        $this->reached += $around;
        [$joins, $joinsWhere] = $this->subqueryJoins($scope);
        if ($this->filters) {
            $filters = self::merge([self::filter($scope->alias, $scope->meta()->class, ' AND ')], $joinsWhere);
            $where = [] === $where ? [['where', $filters]] : self::merge($where, $filters);
        }
        $from = self::merge(\sprintf(' FROM "%s" %s', $scope->meta()->table, $scope->alias), $joins, $where, ')');

        return match ($n->function) {
            'any' => self::merge('EXISTS (SELECT 1', $from),
            'count' => self::merge('(SELECT COUNT(*)', $from),
            'sum' => self::merge('(SELECT COALESCE(SUM(', $value, '), 0)', $from),
            'average' => self::merge('(SELECT ', $this->average($value), $from),
            default => self::merge('(SELECT '.strtoupper($n->function).'(', $value, ')', $from),
        };
    }

    /**
     * @param Parts $value
     *
     * @return Parts
     */
    protected function average(array $value): array
    {
        return self::merge('AVG(', $value, ')');
    }

    /** @return Parts */
    private function call(E\Call $n): array
    {
        if (\in_array($n->function, ['filter', 'sum'], true) || \in_array($n->function, ['any', 'all', 'count'], true) && !$n->args[0] instanceof E\Member) {
            throw new UntranslatableExpression(self::OF_LISTS);
        }
        if (\in_array($n->function, ['any', 'all', 'count'], true)) {
            return $this->collection($n);
        }
        if ('in' !== $n->function) {
            return $this->native($n);
        }
        $value = $n->args[1] ?? null;
        if (!$value instanceof E\Captured) {
            throw new UntranslatableExpression('The list of in_array() must not depend on the entity');
        }
        $several = $this->several($n->args[0]);
        if (null !== $several) {
            return 'entity' === $several['source'][0]
                ? [['tuples', $value->slot, array_column($several['columns'], 'sql'), self::keyTypes(Metadata::for($several['source'][1])), $several['source'][1], $several['null']]]
                : throw new UntranslatableExpression('in_array() cannot compare a value object of several columns: use array_any($values, fn(...) => ... == ...)');
        }

        return [['in', $value->slot, $this->expression($n->args[0]), $this->related($n->args[0]), $this->nullable($n->args[0]), $this->hint($n->args[0])]];
    }

    /**
     * A function of PHP, written with the ones of the database.
     *
     * @return Parts
     */
    protected function native(E\Call $n): array
    {
        if (isset(self::LIKE[$n->function])) {
            $value = $n->args[1] ?? throw new UntranslatableExpression("{$n->function}() needs a text");
            $subject = $this->expression($n->args[0]);
            if ($value instanceof E\Captured) {
                return self::merge('(', $subject, ' LIKE ', [['p', $value->slot, self::LIKE[$n->function]]], ')');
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
    protected function databaseFunction(E\DatabaseFunction $n): array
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
            'format' => $this->formatted($this->local($n->args[0])[0], $format instanceof E\Literal && \is_string($format->value) ? $format->value : throw new UntranslatableExpression('The pattern of format() must be a literal')),
            // whole days of the local time, as PHP: 23 or 25 hours count for one day when the time changes
            'days' => $this->daysBetween($this->local($n->args[0])[0], $this->local($n->args[1])[0]),
            default => $this->instant($n),
        };
    }

    /**
     * A local time as a text.
     *
     * @param Parts $local
     *
     * @return Parts
     */
    protected function formatted(array $local, string $format): array
    {
        return self::merge('TO_CHAR(', $local, ', \''.str_replace("'", "''", DateFormat::toChar($format)).'\')');
    }

    /**
     * @param Parts $from
     * @param Parts $to
     *
     * @return Parts
     */
    protected function daysBetween(array $from, array $to): array
    {
        return self::merge('CAST(ABS(EXTRACT(DAY FROM (', $from, ' - ', $to, '))) AS INTEGER)');
    }

    /**
     * A local time after a duration.
     *
     * @param Parts $local
     *
     * @return Parts
     */
    protected function shifted(array $local, int $slot): array
    {
        return [['shift', $slot, $local]];
    }

    /**
     * The local time of an instant in a time zone, or the instant of a local time.
     *
     * @param Parts $date
     * @param Parts $zone
     *
     * @return Parts
     */
    protected function atZone(array $date, array $zone, bool $toLocal): array
    {
        return self::merge('(', $date, ' AT TIME ZONE ', $zone, ')');
    }

    /** The type of CAST for a date, with or without time zone. */
    protected function dateType(bool $local): string
    {
        return $local ? 'TIMESTAMP' : 'TIMESTAMPTZ';
    }

    /**
     * The local time of a date, without time zone, and its time zone: the one of PHP, unless setTimezone() gives another.
     *
     * @return array{Parts, Parts}
     */
    protected function local(E\Node $n): array
    {
        $argument = $n instanceof E\Call ? $n->args[1] ?? null : null;
        if ($n instanceof E\Call && 'modify' === $n->function && $argument instanceof E\Captured) {
            [$local, $zone] = $this->local($n->args[0]);

            return [$this->shifted($local, $argument->slot), $zone];
        }
        $zone = [['zone', $n instanceof E\Call && 'setTimezone' === $n->function && $argument instanceof E\Captured ? $argument->slot : null]];

        return [
            $n instanceof E\Member && $this->isLocal($n) ? self::merge('CAST(', $this->expression($n), ' AS '.$this->dateType(true).')') : $this->atZone($this->instant($n), $zone, true),
            $zone,
        ];
    }

    /**
     * A date as an instant, whatever its time zone.
     *
     * @return Parts
     */
    protected function instant(E\Node $n): array
    {
        if ($n instanceof E\Call && 'setTimezone' === $n->function) {
            return $this->instant($n->args[0]);
        }
        if ($n instanceof E\Call && 'modify' === $n->function || $n instanceof E\Member && $this->isLocal($n)) {
            [$local, $zone] = $this->local($n);

            return $this->atZone($local, $zone, false);
        }
        $this->checkDate($n);

        return $n instanceof E\Captured ? self::merge('CAST(', $this->expression($n), ' AS '.$this->dateType(false).')') : $this->expression($n);
    }

    protected function isDate(E\Node $n): bool
    {
        return is_a($this->type($n) ?? '', \DateTimeInterface::class, true);
    }

    protected function checkDate(E\Node $n): void
    {
        $type = $this->type($n);
        if (null !== $type && !is_a($type, \DateTimeInterface::class, true)) {
            throw new UntranslatableExpression('modify(), setTimezone(), format() and diff() are the ones of a date');
        }
    }

    /** Whether the column of a date has no time zone: it then holds the local time of PHP. Its type must be declared. */
    private function isLocal(E\Member $n): bool
    {
        return \in_array($this->localType($n), ['timestamp without time zone', 'date'], true);
    }

    /** The type of the column that a captured value is compared with, when it changes how this value is sent: see Dialect::value(). */
    protected function hint(E\Node $n): ?string
    {
        return $this->localType($n);
    }

    /** The type of the column of a date or a time without time zone, null for any other value. */
    protected function localType(E\Node $n): ?string
    {
        if (!$n instanceof E\Member || null !== $this->scopes[$n->scope]->columns) {
            return null;
        }
        ['meta' => $meta, 'property' => $property] = $this->resolve($n);

        return self::zoneless($meta->fields[$property]['sqlType'] ?? null);
    }

    /** A type of column without time zone, null for any other one. */
    public static function zoneless(?string $sqlType): ?string
    {
        $type = null === $sqlType ? '' : ColumnType::base(ColumnType::normalize($sqlType));

        return \in_array($type, ['timestamp without time zone', 'date', 'time without time zone'], true) ? $type : null;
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

        return isset($meta->fields[$property]) || isset($meta->objects[$property]) ? null : $meta->relation($property)['target'];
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
        $several = $this->several($n);
        if (null !== $several) {
            return \in_array(true, array_column($several['columns'], 'nullable'), true);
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
