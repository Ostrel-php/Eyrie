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
 */
final class Query
{
    /** @var list<\Closure> */
    private array $wheres = [];
    /** @var list<array{\Closure, \SortDirection}> */
    private array $orders = [];
    private ?\Closure $projection = null;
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

    /** @return array{0: string, 1: list<mixed>} */
    public function toSql(): array
    {
        [$sql, $params] = $this->compile();

        return [$sql, $params];
    }

    /** @return list<R> */
    public function toList(): array
    {
        [$sql, $params, $plan, $slots] = $this->compile();
        $rows = $this->db->fetchAll($sql, $params);

        /** @var list<R> $results the entities without select(), the projections with it */
        $results = null === $plan ? array_map(Hydrator::for($this->class), $rows) : $this->materialize($rows, $plan, $slots);

        return $results;
    }

    /** @return R|null */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /** @return array{0: string, 1: list<mixed>, 2: ?Plan, 3: list<mixed>} */
    private function compile(): array
    {
        $meta = Metadata::for($this->class);
        $compiler = $this->db->compiler;
        $sql = 'SELECT ';
        $params = $slots = [];
        $plan = null;

        if (null !== $this->projection) {
            [$artifact, $slots] = $compiler->compile($this->projection, 'select', $this->class);
            Renderer::render($artifact['parts'], $slots, $sql, $params);
            $plan = $artifact['plan'] ?? null;
        } else {
            $sql .= implode(', ', array_map(static fn ($f) => 't0."'.$f['column'].'"', $meta->fields));
        }
        $sql .= ' FROM "'.$meta->table.'" t0';

        foreach ($this->wheres as $i => $where) {
            $sql .= 0 === $i ? ' WHERE ' : ' AND ';
            [$artifact, $values] = $compiler->compile($where, 'where', $this->class);
            Renderer::render($artifact['parts'], $values, $sql, $params);
        }
        foreach ($this->orders as $i => [$key, $direction]) {
            $sql .= 0 === $i ? ' ORDER BY ' : ', ';
            [$artifact, $values] = $compiler->compile($key, 'order', $this->class);
            Renderer::render($artifact['parts'], $values, $sql, $params);
            $sql .= \SortDirection::Descending === $direction ? ' DESC' : ' ASC';
        }
        if (null !== $this->limit) {
            $sql .= ' LIMIT '.$this->limit;
        }
        if ($this->offset > 0) {
            $sql .= ' OFFSET '.$this->offset;
        }

        return [$sql, $params, $plan, $slots];
    }

    /**
     * @param list<list<int|float|string|bool|null>> $rows
     * @param Plan                                   $plan
     * @param list<mixed>                            $slots
     *
     * @return list<mixed>
     */
    private function materialize(array $rows, array $plan, array $slots): array
    {
        $meta = Metadata::for($this->class);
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
                $values[$key] = null === $arg[2] ? $value : Converter::fromDb($value, $meta->field($arg[2])['type']);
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
