<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Expression as E;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Sql\Renderer;
use Eyrie\Sql\SqlTranslator;

/**
 * Immutable LINQ-style query: every operator returns a new instance.
 *
 * @template E of object the entity, received by every closure
 * @template R = E the type of the results, changed by select()
 *
 * @phpstan-import-type Plan from SqlTranslator
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type OneToManyRelation from Metadata
 * @phpstan-import-type ManyToManyRelation from Metadata
 *
 * @phpstan-type Collection array{kind: 'many', parent: string, property: string, owner: class-string, relation: OneToManyRelation|ManyToManyRelation, includes: list<non-empty-list<\Closure>>}
 * @phpstan-type Load array{kind: 'one', parent: string, property: string, class: class-string, offset: int, count: int, id: int}|Collection
 */
final class Query
{
    /** @var list<\Closure|array{E\Node, list<mixed>}> closures, or expressions built by wherePath() with their values */
    private array $wheres = [];
    /** @var list<array{\Closure|E\Node, \SortDirection}> */
    private array $orders = [];
    private ?\Closure $projection = null;
    /** @var array{\Closure, \Closure}|null key and result closures of groupBy() */
    private ?array $grouping = null;
    /** @var list<non-empty-list<\Closure>> navigation, then the navigations from the entities it reaches */
    private array $includes = [];
    private ?int $limit = null;
    private int $offset = 0;

    /** @param class-string<E> $class */
    public function __construct(
        private readonly Database $db,
        private readonly string $class,
    ) {
    }

    /** @return class-string<E> the entity read by the query */
    public function entity(): string
    {
        return $this->class;
    }

    /**
     * @param \Closure(E): mixed $predicate
     *
     * @return self<E, R>
     */
    public function where(\Closure $predicate): self
    {
        $q = clone $this;
        $q->wheres[] = $predicate;

        return $q;
    }

    /**
     * @param \Closure(E): mixed $key
     *
     * @return self<E, R>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->orders[] = [$key, $direction];

        return $q;
    }

    /**
     * Sorts by a property known at run time, such as a sort field sent by a client: `orderByPath('user.email')`.
     * The path is checked against the mapping.
     *
     * @return self<E, R>
     */
    public function orderByPath(string $path, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->orders[] = [new E\Member(0, explode('.', $path)), $direction];

        return $q;
    }

    /**
     * Filters on a property known at run time, such as a filter sent by a client: `wherePath('age', '>=', 18)`.
     * The path is checked against the mapping, and the value is sent as a parameter.
     *
     * @param '='|'<>'|'<'|'<='|'>'|'>='|'in'|'startsWith'|'endsWith'|'contains' $operator   `in` takes a list
     * @param bool                                                               $ignoreCase for the text operators
     *
     * @return self<E, R>
     */
    public function wherePath(string $path, string $operator, mixed $value, bool $ignoreCase = false): self
    {
        $member = new E\Member(0, explode('.', $path));
        $text = \in_array($operator, ['startsWith', 'endsWith', 'contains'], true);
        if ($text && $ignoreCase) {
            $member = new E\Call('lower', [$member]);
            $value = \is_string($value) ? mb_strtolower($value) : $value;
        }
        $node = match ($operator) {
            '=' => new E\Binary(E\Op::Eq, $member, new E\Captured(0)),
            '<>' => new E\Binary(E\Op::Neq, $member, new E\Captured(0)),
            '<' => new E\Binary(E\Op::Lt, $member, new E\Captured(0)),
            '<=' => new E\Binary(E\Op::Lte, $member, new E\Captured(0)),
            '>' => new E\Binary(E\Op::Gt, $member, new E\Captured(0)),
            '>=' => new E\Binary(E\Op::Gte, $member, new E\Captured(0)),
            'in', 'startsWith', 'endsWith', 'contains' => new E\Call($operator, [$member, new E\Captured(0)]),
        };
        $q = clone $this;
        $q->wheres[] = [$node, [$value]];

        return $q;
    }

    /**
     * @param \Closure(E): mixed $key
     *
     * @return self<E, R>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * @template S
     *
     * @param \Closure(E): S $projection
     *
     * @return self<E, S>
     */
    public function select(\Closure $projection): self
    {
        $q = clone $this;
        $q->projection = $projection;

        return $q;
    }

    /** @return self<E, R> */
    public function take(int $count): self
    {
        $q = clone $this;
        $q->limit = $count;

        return $q;
    }

    /** @return self<E, R> */
    public function skip(int $count): self
    {
        $q = clone $this;
        $q->offset = $count;

        return $q;
    }

    /**
     * Loads relations with the entities: `include(fn(Order $o) => $o->user->country)` joins the relations to one entity,
     * `include(fn(User $u) => $u->orders)` loads a collection with a second query, and
     * `include(fn(User $u) => [$u->orders, $u->country])` loads several paths.
     * The next closures start from the entities reached by the previous one, to go through a collection:
     * `include(fn(Country $c) => $c->users, fn(User $u) => $u->orders)`. Ignored with select().
     *
     * @param \Closure(E): mixed $navigation
     *
     * @return self<E, R>
     */
    public function include(\Closure $navigation, \Closure ...$then): self
    {
        $q = clone $this;
        $q->includes[] = [$navigation, ...array_values($then)];

        return $q;
    }

    /**
     * Groups the rows by a key, and turns each group into a result with the native PHP functions:
     * `count($rows)`, `array_sum(array_column($rows, 'amount'))`, `min()` and `max()` of `array_map(fn(...) => ..., $rows)`.
     * The groups are ordered by key.
     *
     * @template K
     * @template S
     *
     * @param \Closure(E): K                    $key
     * @param \Closure(K, non-empty-list<E>): S $result a group always has rows
     *
     * @return self<E, S>
     */
    public function groupBy(\Closure $key, \Closure $result): self
    {
        $q = clone $this;
        $q->grouping = [$key, $result];
        $q->projection = null;

        return $q;
    }

    /** Number of matching rows, after take() and skip(). */
    public function count(): int
    {
        return (int) $this->aggregate('COUNT(*)', null)[0];
    }

    /**
     * Whether a row matches: `any()`, or `any(fn(Order $o) => $o->amount > 500)` as a shortcut of where().
     *
     * @param (\Closure(E): mixed)|null $predicate
     */
    public function any(?\Closure $predicate = null): bool
    {
        $query = null === $predicate ? $this : $this->where($predicate);
        $meta = Metadata::for($this->class);
        $c = $query->clauses();
        $value = $this->db->fetchAll('SELECT EXISTS (SELECT 1 FROM "'.$meta->table.'" t0'.$query->tail($c).')', $c['params'])[0][0] ?? false;

        return true === Converter::fromDb($value, 'bool');
    }

    /**
     * Sum of a value over the matching rows: 0 when there is none, as array_sum([]).
     *
     * @param \Closure(E): (int|float|null) $selector
     */
    public function sum(\Closure $selector): int|float
    {
        return self::number($this->aggregate('SUM(v)', $selector)[0]) ?? 0;
    }

    /**
     * Average of a value over the matching rows, null when there is none.
     *
     * @param \Closure(E): (int|float|null) $selector
     */
    public function average(\Closure $selector): ?float
    {
        $average = self::number($this->aggregate('AVG(v)', $selector)[0]);

        return null === $average ? null : (float) $average;
    }

    /**
     * Smallest value over the matching rows, null when there is none.
     *
     * @template V
     *
     * @param \Closure(E): V $selector
     *
     * @return V|null
     */
    public function min(\Closure $selector): mixed
    {
        return $this->extreme('MIN(v)', $selector);
    }

    /**
     * Largest value over the matching rows, null when there is none.
     *
     * @template V
     *
     * @param \Closure(E): V $selector
     *
     * @return V|null
     */
    public function max(\Closure $selector): mixed
    {
        return $this->extreme('MAX(v)', $selector);
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function toSql(): array
    {
        [$sql, $params] = $this->compile();

        return [$sql, $params];
    }

    /** @return list<R> */
    public function toList(): array
    {
        [$sql, $params, $plan, $slots, $loads, $keyType] = $this->compile();
        $rows = $this->db->iterate($sql, $params);

        /** @var list<R> $results the entities without select(), the projections with it */
        $results = null === $plan ? $this->hydrate($rows, $loads) : $this->materialize($rows, $plan, $slots, $keyType);

        return $results;
    }

    /** @return R|null */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /**
     * Deletes the matching rows in one statement, without loading them.
     *
     * @return int number of deleted rows
     */
    public function delete(): int
    {
        [$table, $where, $params] = $this->target();

        return $this->db->execute('DELETE FROM '.$table.$where, $params);
    }

    /**
     * Updates the matching rows in one statement, without loading them: `update(fn(User $u) => ['age' => $u->age + 1])`.
     *
     * @param \Closure(E): array<string, mixed> $values new values by property, computed from the columns of the entity
     *
     * @return int number of updated rows
     */
    public function update(\Closure $values): int
    {
        $sql = '';
        $params = [];
        [$artifact, $slots] = $this->db->compiler->compile($values, 'update', $this->class);
        Renderer::render($artifact['parts'], $slots, $sql, $params);
        [$table, $where, $whereParams] = $this->target();

        return $this->db->execute('UPDATE '.$table.' SET '.$sql.$where, [...$params, ...$whereParams]);
    }

    /**
     * The table and filter of a set-based statement. Joins, order and paging go to a subquery on the primary key.
     *
     * @return array{0: string, 1: string, 2: list<mixed>} table, WHERE clause, parameters
     */
    private function target(): array
    {
        $meta = Metadata::for($this->class);
        $table = '"'.$meta->table.'" AS t0';
        $c = $this->clauses();
        if ([] === $c['joins'] && '' === $c['order'] && null === $this->limit && 0 === $this->offset) {
            return [$table, $c['where'], $c['params']];
        }
        $id = 't0."'.$meta->idColumn().'"';

        return [$table, ' WHERE '.$id.' IN (SELECT '.$id.' FROM "'.$meta->table.'" t0'.$this->tail($c).')', $c['params']];
    }

    /** @return array{0: string, 1: list<mixed>, 2: ?Plan, 3: list<mixed>, 4: array<string, Load>, 5: ?string} */
    private function compile(): array
    {
        $meta = Metadata::for($this->class);
        $select = '';
        $selectParams = $slots = $loads = [];
        $plan = null;
        $joins = [];

        $keyType = null;

        if (null !== $this->grouping) {
            // SELECT key, aggregates ... GROUP BY 1 ORDER BY 1
            [$artifact, $values] = $this->db->compiler->compile($this->grouping[0], 'select', $this->class);
            Renderer::render($artifact['parts'], $values, $select, $selectParams);
            $keyType = ($artifact['plan']['args'][0] ?? null)[2] ?? null;
            $joins = array_fill_keys($artifact['joins'], true);
            [$artifact, $slots] = $this->db->compiler->compile($this->grouping[1], 'group', $this->class);
            if ([] !== $artifact['parts']) {
                $select .= ', ';
                Renderer::render($artifact['parts'], $slots, $select, $selectParams);
            }
            $plan = $artifact['plan'] ?? null;
            $joins += array_fill_keys($artifact['joins'], true);
        } elseif (null !== $this->projection) {
            [$artifact, $slots] = $this->db->compiler->compile($this->projection, 'select', $this->class);
            Renderer::render($artifact['parts'], $slots, $select, $selectParams);
            $plan = $artifact['plan'] ?? null;
            $joins = array_fill_keys($artifact['joins'], true);
        } else {
            $select = self::columns('t0', $meta);
            $loads = $this->loads($meta, $select, $joins);
        }
        $c = $this->clauses($joins);
        if (null !== $this->grouping) {
            if ('' !== $c['order']) {
                throw new \LogicException('orderBy() cannot be combined with groupBy() yet: the groups are ordered by key');
            }
            [$c['where'], $c['order']] = [$c['where'].' GROUP BY 1', ' ORDER BY 1'];
        }

        return ['SELECT '.$select.' FROM "'.$meta->table.'" t0'.$this->tail($c), [...$selectParams, ...$c['params']], $plan, $slots, $loads, $keyType];
    }

    /**
     * Translates the where() and orderBy() closures, and collects the joins they need.
     *
     * @param array<string, true> $joins joins already needed, kept first
     *
     * @return array{joins: array<string, true>, where: string, order: string, params: list<mixed>}
     */
    private function clauses(array $joins = []): array
    {
        $where = $order = '';
        $whereParams = $orderParams = [];
        foreach ($this->wheres as $i => $condition) {
            $where .= 0 === $i ? ' WHERE ' : ' AND ';
            [$artifact, $values] = \is_array($condition) ? $this->expression(...$condition) : $this->db->compiler->compile($condition, 'where', $this->class);
            Renderer::render($artifact['parts'], $values, $where, $whereParams);
            $joins += array_fill_keys($artifact['joins'], true);
        }
        foreach ($this->orders as $i => [$key, $direction]) {
            $order .= 0 === $i ? ' ORDER BY ' : ', ';
            [$artifact, $values] = $key instanceof E\Node ? $this->expression($key, []) : $this->db->compiler->compile($key, 'order', $this->class);
            Renderer::render($artifact['parts'], $values, $order, $orderParams);
            $order .= \SortDirection::Descending === $direction ? ' DESC' : ' ASC';
            $joins += array_fill_keys($artifact['joins'], true);
        }

        return ['joins' => $joins, 'where' => $where, 'order' => $order, 'params' => [...$whereParams, ...$orderParams]];
    }

    /**
     * Translates an expression built at run time: small trees, translated without parsing or cache.
     *
     * @param list<mixed> $values
     *
     * @return array{0: array{parts: Parts, joins: list<string>}, 1: list<mixed>}
     */
    private function expression(E\Node $node, array $values): array
    {
        $translator = new SqlTranslator(Metadata::for($this->class));
        $parts = $translator->predicate($node);

        return [['parts' => $parts, 'joins' => $translator->joins()], $values];
    }

    /**
     * Joins, filter, order and paging, after the FROM clause.
     *
     * @param array{joins: array<string, true>, where: string, order: string, params: list<mixed>} $c
     */
    private function tail(array $c): string
    {
        $sql = '';
        foreach (array_keys($c['joins']) as $join) {
            $sql .= ' '.$join;
        }
        $sql .= $c['where'].$c['order'];
        if (null !== $this->limit) {
            $sql .= ' LIMIT '.$this->limit;
        }
        if ($this->offset > 0) {
            $sql .= ' OFFSET '.$this->offset;
        }

        return $sql;
    }

    /**
     * Resolves the include() paths: joins and selects the relations to one entity, plans the collections.
     *
     * @param array<string, true> $joins
     *
     * @return array<string, Load> by path
     */
    private function loads(Metadata $root, string &$select, array &$joins): array
    {
        $loads = [];
        $columns = \count($root->fields);
        foreach ($this->includes as $include) {
            $this->load($include, 't0', $root, '', $select, $joins, $loads, $columns);
        }

        return $loads;
    }

    /**
     * @param non-empty-list<\Closure> $include
     * @param string                   $alias   where the first closure starts, with its entity and path
     * @param array<string, true>      $joins
     * @param array<string, Load>      $loads
     * @param int                      $columns number of selected columns
     */
    private function load(array $include, string $alias, Metadata $meta, string $path, string &$select, array &$joins, array &$loads, int &$columns): void
    {
        $then = \array_slice($include, 1);
        $paths = $this->db->compiler->compile($include[0], 'include', $meta->class)[0]['paths'] ?? [];
        if ([] !== $then && 1 !== \count($paths)) {
            throw new \LogicException('include() can only continue from a single path: call it once for each path');
        }
        [$start, $root, $prefix] = [$alias, $meta, $path];
        foreach ($paths as $properties) {
            [$alias, $meta, $path] = [$start, $root, $prefix];
            foreach ($properties as $i => $property) {
                $relation = $meta->relation($property);
                $key = '' === $path ? $property : $path.'.'.$property;
                if ('one-to-many' === $relation['kind'] || 'many-to-many' === $relation['kind']) {
                    if ($i !== array_key_last($properties)) {
                        throw new \LogicException("{$meta->class}::\${$property} is a collection: continue from its entities with a second closure, include(fn(...) => ...->{$property}, fn(...) => ...)");
                    }
                    $load = $loads[$key] ?? null;
                    $loads[$key] = ['kind' => 'many', 'parent' => $path, 'property' => $property, 'owner' => $meta->class, 'relation' => $relation, 'includes' => [
                        ...(null !== $load && 'many' === $load['kind'] ? $load['includes'] : []),
                        ...([] === $then ? [] : [$then]),
                    ]];
                    continue 2;
                }
                [$alias, $join] = SqlTranslator::join($alias, $meta, $property, $relation);
                $joins[$join] = true;
                $meta = Metadata::for($relation['target']);
                if (!isset($loads[$key])) {
                    $select .= ', '.self::columns($alias, $meta);
                    $loads[$key] = ['kind' => 'one', 'parent' => $path, 'property' => $property, 'class' => $meta->class, 'offset' => $columns, 'count' => \count($meta->fields), 'id' => $columns + (int) array_search($meta->id, array_keys($meta->fields), true)];
                    $columns += \count($meta->fields);
                }
                $path = $key;
            }
            if ([] !== $then) {
                $this->load($then, $alias, $meta, $path, $select, $joins, $loads, $columns);
            }
        }
    }

    /**
     * @param iterable<list<int|float|string|bool|null>> $rows
     * @param array<string, Load>                        $loads
     *
     * @return list<object>
     */
    private function hydrate(iterable $rows, array $loads): array
    {
        $root = Hydrator::for($this->class);
        $count = \count(Metadata::for($this->class)->fields);
        $results = $entities = [];
        foreach ($rows as $row) {
            $entity = $root(\array_slice($row, 0, $count));
            $objects = ['' => $entity];
            foreach ($loads as $key => $load) {
                if ('one' !== $load['kind']) {
                    continue;
                }
                $object = null === $row[$load['id']] ? null : Hydrator::for($load['class'])(\array_slice($row, $load['offset'], $load['count']));
                $objects[$key] = $object;
                if (null !== $objects[$load['parent']]) {
                    Hydrator::assign($objects[$load['parent']], $load['property'], $object);
                }
            }
            $results[] = $entity;
            $entities[] = $objects;
        }
        foreach ($loads as $load) {
            if ('many' === $load['kind']) {
                $this->loadCollection($load, array_values(array_filter(array_column($entities, $load['parent']))));
            }
        }

        return $results;
    }

    /**
     * Loads a collection of every parent with a single query, then groups it by parent.
     *
     * @param Collection   $load
     * @param list<object> $parents
     */
    private function loadCollection(array $load, array $parents): void
    {
        if ([] === $parents) {
            return;
        }
        $key = Metadata::for($load['owner'])->id;
        $ids = [];
        foreach ($parents as $parent) {
            $id = Hydrator::read($parent, $key);
            $ids[] = \is_int($id) || \is_string($id) ? $id : throw new \LogicException('Only int and string primary keys are supported');
        }
        $query = new self($this->db, $load['relation']['target']);
        $query->includes = $load['includes'];
        $children = $query->ownedBy($load['relation'], array_values(array_unique($ids)));
        foreach ($parents as $i => $parent) {
            Hydrator::assign($parent, $load['property'], $children[$ids[$i]] ?? []);
        }
    }

    /**
     * The entities of a collection, with their own includes, by primary key of their owner.
     *
     * @param OneToManyRelation|ManyToManyRelation $relation
     * @param list<int|string>                     $ids
     *
     * @return array<int|string, non-empty-list<object>>
     */
    private function ownedBy(array $relation, array $ids): array
    {
        $meta = Metadata::for($this->class);
        [$owner, $link] = SqlTranslator::owner('t0', $relation);
        $select = self::columns('t0', $meta);
        $joins = $owners = $children = [];
        $loads = $this->loads($meta, $select, $joins);
        $sql = \sprintf(
            'SELECT %s, %s FROM "%s" t0%s WHERE %2$s = ANY(?) ORDER BY t0."%s"',
            $select, $owner, $meta->table, $link.implode('', array_map(static fn (string $join) => ' '.$join, array_keys($joins))), $meta->idColumn(),
        );
        // the last column is the owner: kept apart while the rows are streamed to the hydration
        $rows = (function () use ($sql, $ids, &$owners): \Generator {
            foreach ($this->db->iterate($sql, [Converter::toArray($ids)]) as $row) {
                $owners[] = (string) array_pop($row);
                yield $row;
            }
        })();
        foreach ($this->hydrate($rows, $loads) as $i => $entity) {
            $children[$owners[$i] ?? ''][] = $entity;
        }

        return $children;
    }

    /**
     * Runs an aggregate over the matching rows, as `SELECT AGG(v) FROM (SELECT <value> AS v FROM ...) s`: the subquery keeps take() and skip().
     *
     * @return array{0: int|float|string|bool|null, 1: ?string} value, PHP type of the selected property
     */
    private function aggregate(string $function, ?\Closure $selector): array
    {
        $meta = Metadata::for($this->class);
        $select = '1';
        $params = $joins = [];
        $type = null;
        if (null !== $selector) {
            $select = '';
            [$artifact, $slots] = $this->db->compiler->compile($selector, 'select', $this->class);
            if ('scalar' !== ($artifact['plan']['shape'] ?? null)) {
                throw new \LogicException('An aggregate needs a single value, such as fn(Order $o) => $o->amount');
            }
            Renderer::render($artifact['parts'], $slots, $select, $params);
            $type = ($artifact['plan']['args'][0] ?? null)[2] ?? null;
            $joins = array_fill_keys($artifact['joins'], true);
        }
        $c = $this->clauses($joins);
        $sql = 'SELECT '.$function.' FROM (SELECT '.$select.' AS v FROM "'.$meta->table.'" t0'.$this->tail($c).') s';

        return [$this->db->fetchAll($sql, [...$params, ...$c['params']])[0][0] ?? null, $type];
    }

    private function extreme(string $function, \Closure $selector): mixed
    {
        [$value, $type] = $this->aggregate($function, $selector);

        return null === $type ? self::number($value) ?? $value : Converter::fromDb($value, $type);
    }

    /** PostgreSQL returns NUMERIC values, such as averages, as strings. */
    private static function number(int|float|string|bool|null $value): int|float|null
    {
        return match (true) {
            \is_int($value), \is_float($value) => $value,
            \is_string($value) && is_numeric($value) => str_contains($value, '.') || str_contains(strtolower($value), 'e') ? (float) $value : (int) $value,
            default => null,
        };
    }

    private static function columns(string $alias, Metadata $meta): string
    {
        return implode(', ', array_map(static fn (array $field) => $alias.'."'.$field['column'].'"', $meta->fields));
    }

    /**
     * @param iterable<list<int|float|string|bool|null>> $rows
     * @param Plan                                       $plan
     * @param list<mixed>                                $slots
     * @param ?string                                    $keyType PHP type of the key of a group
     *
     * @return list<mixed>
     */
    private function materialize(iterable $rows, array $plan, array $slots, ?string $keyType = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $key => $arg) {
                if ('k' === $arg[0]) {
                    $values[$key] = null === $keyType ? $row[0] : Converter::fromDb($row[0], $keyType);
                    continue;
                }
                if ('v' === $arg[0]) {
                    $values[$key] = $slots[$arg[1]];
                    continue;
                }
                $value = $row[$arg[1]];
                // a property selected as is keeps its PHP type, a computed column stays as the database returns it
                $values[$key] = null === $arg[2] ? $value : Converter::fromDb($value, $arg[2]);
            }
            $out[] = match ($plan['shape']) {
                'new' => new ($plan['class'] ?? throw new \LogicException('A projection into an object has no class'))(...$values),
                'array' => $values,
                default => $values[0],
            };
        }

        return $out;
    }
}
