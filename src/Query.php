<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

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
 *
 * @phpstan-type Load array{kind: 'one', parent: string, property: string, class: class-string, offset: int, count: int, id: int}|array{kind: 'many', parent: string, property: string, owner: class-string, target: class-string, mappedBy: string}
 */
final class Query
{
    /** @var list<\Closure> */
    private array $wheres = [];
    /** @var list<array{\Closure, \SortDirection}> */
    private array $orders = [];
    private ?\Closure $projection = null;
    /** @var list<\Closure> */
    private array $includes = [];
    private ?int $limit = null;
    private int $offset = 0;

    /** @param class-string<E> $class */
    public function __construct(
        private readonly Database $db,
        private readonly string $class,
    ) {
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
     * Loads relations with the entities: `include(fn(Order $o) => $o->user->country)` joins many-to-one relations,
     * `include(fn(User $u) => $u->orders)` loads a collection with a second query, and
     * `include(fn(User $u) => [$u->orders, $u->country])` loads several paths. Ignored with select().
     *
     * @param \Closure(E): mixed $navigation
     *
     * @return self<E, R>
     */
    public function include(\Closure $navigation): self
    {
        $q = clone $this;
        $q->includes[] = $navigation;

        return $q;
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
        [$sql, $params, $plan, $slots, $loads] = $this->compile();
        $rows = $this->db->iterate($sql, $params);

        /** @var list<R> $results the entities without select(), the projections with it */
        $results = null === $plan ? $this->hydrate($rows, $loads) : $this->materialize($rows, $plan, $slots);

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

    /** @return array{0: string, 1: list<mixed>, 2: ?Plan, 3: list<mixed>, 4: array<string, Load>} */
    private function compile(): array
    {
        $meta = Metadata::for($this->class);
        $select = '';
        $selectParams = $slots = $loads = [];
        $plan = null;
        $joins = [];

        if (null !== $this->projection) {
            [$artifact, $slots] = $this->db->compiler->compile($this->projection, 'select', $this->class);
            Renderer::render($artifact['parts'], $slots, $select, $selectParams);
            $plan = $artifact['plan'] ?? null;
            $joins = array_fill_keys($artifact['joins'], true);
        } else {
            $select = self::columns('t0', $meta);
            $loads = $this->loads($meta, $select, $joins);
        }
        $c = $this->clauses($joins);

        return ['SELECT '.$select.' FROM "'.$meta->table.'" t0'.$this->tail($c), [...$selectParams, ...$c['params']], $plan, $slots, $loads];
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
        foreach ($this->wheres as $i => $closure) {
            $where .= 0 === $i ? ' WHERE ' : ' AND ';
            [$artifact, $values] = $this->db->compiler->compile($closure, 'where', $this->class);
            Renderer::render($artifact['parts'], $values, $where, $whereParams);
            $joins += array_fill_keys($artifact['joins'], true);
        }
        foreach ($this->orders as $i => [$closure, $direction]) {
            $order .= 0 === $i ? ' ORDER BY ' : ', ';
            [$artifact, $values] = $this->db->compiler->compile($closure, 'order', $this->class);
            Renderer::render($artifact['parts'], $values, $order, $orderParams);
            $order .= \SortDirection::Descending === $direction ? ' DESC' : ' ASC';
            $joins += array_fill_keys($artifact['joins'], true);
        }

        return ['joins' => $joins, 'where' => $where, 'order' => $order, 'params' => [...$whereParams, ...$orderParams]];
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
     * Resolves the include() paths: joins and selects the many-to-one relations, plans the collections.
     *
     * @param array<string, true> $joins
     *
     * @return array<string, Load> by path
     */
    private function loads(Metadata $root, string &$select, array &$joins): array
    {
        $loads = [];
        $columns = \count($root->fields);
        foreach ($this->includes as $closure) {
            [$artifact] = $this->db->compiler->compile($closure, 'include', $this->class);
            foreach ($artifact['paths'] ?? [] as $path) {
                [$alias, $meta, $parent] = ['t0', $root, ''];
                foreach ($path as $i => $property) {
                    $relation = $meta->relation($property);
                    $key = '' === $parent ? $property : $parent.'.'.$property;
                    if ('one-to-many' === $relation['kind']) {
                        if ($i !== array_key_last($path)) {
                            throw new \LogicException("include() cannot load relations through the collection {$meta->class}::\${$property} yet");
                        }
                        $loads[$key] ??= ['kind' => 'many', 'parent' => $parent, 'property' => $property, 'owner' => $meta->class, 'target' => $relation['target'], 'mappedBy' => $relation['mappedBy']];
                        break;
                    }
                    [$alias, $join] = SqlTranslator::join($alias, $property, $relation);
                    $joins[$join] = true;
                    $meta = Metadata::for($relation['target']);
                    if (!isset($loads[$key])) {
                        $select .= ', '.self::columns($alias, $meta);
                        $loads[$key] = ['kind' => 'one', 'parent' => $parent, 'property' => $property, 'class' => $meta->class, 'offset' => $columns, 'count' => \count($meta->fields), 'id' => $columns + (int) array_search($meta->id, array_keys($meta->fields), true)];
                        $columns += \count($meta->fields);
                    }
                    $parent = $key;
                }
            }
        }

        return $loads;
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
     * Loads a one-to-many relation of every parent with a single query, then groups it by parent.
     *
     * @param array{kind: 'many', parent: string, property: string, owner: class-string, target: class-string, mappedBy: string} $load
     * @param list<object>                                                                                                       $parents
     */
    private function loadCollection(array $load, array $parents): void
    {
        if ([] === $parents) {
            return;
        }
        $owner = Metadata::for($load['owner']);
        $target = Metadata::for($load['target']);
        $back = $target->relation($load['mappedBy']);
        if ('many-to-one' !== $back['kind']) {
            throw new \LogicException("{$target->class}::\${$load['mappedBy']} must be a many-to-one relation");
        }
        $ids = [];
        foreach ($parents as $parent) {
            $id = Hydrator::read($parent, $owner->id);
            $ids[\is_int($id) || \is_string($id) ? $id : throw new \LogicException('Only int and string primary keys are supported')] = true;
        }
        // shortcut: one IN list, limited to 65535 parameters by PostgreSQL; split it when larger pages are needed.
        $sql = \sprintf(
            'SELECT %s, t0."%s" FROM "%s" t0 WHERE t0."%s" IN (%s) ORDER BY t0."%s"',
            self::columns('t0', $target), $back['column'], $target->table, $back['column'], implode(', ', array_fill(0, \count($ids), '?')), $target->idColumn(),
        );
        $hydrate = Hydrator::for($target->class);
        $count = \count($target->fields);
        $children = [];
        foreach ($this->db->fetchAll($sql, array_keys($ids)) as $row) {
            $children[(string) $row[$count]][] = $hydrate(\array_slice($row, 0, $count));
        }
        foreach ($parents as $parent) {
            $id = Hydrator::read($parent, $owner->id);
            Hydrator::assign($parent, $load['property'], $children[\is_scalar($id) ? (string) $id : ''] ?? []);
        }
    }

    private static function columns(string $alias, Metadata $meta): string
    {
        return implode(', ', array_map(static fn (array $field) => $alias.'."'.$field['column'].'"', $meta->fields));
    }

    /**
     * @param iterable<list<int|float|string|bool|null>> $rows
     * @param Plan                                       $plan
     * @param list<mixed>                                $slots
     *
     * @return list<mixed>
     */
    private function materialize(iterable $rows, array $plan, array $slots): array
    {
        $out = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $key => $arg) {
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
