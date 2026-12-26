<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Sql\Mysql;
use Eyrie\Sql\SqlTranslator;

/**
 * The groups of `Query::groupBy()`. As in PHP on the list of results, the closures receive the result of each group:
 * `->where(fn(Sales $s) => $s->total > 100)->orderByDescending(fn(Sales $s) => $s->total)->take(10)`.
 * Immutable: every operator returns a new instance.
 *
 * @template-covariant S
 *
 * @phpstan-import-type Plan from SqlTranslator
 */
final class Groups
{
    /** @var list<\Closure> */
    private array $wheres = [];
    /** @var list<array{\Closure, \SortDirection}> */
    private array $orders = [];
    private ?int $limit = null;
    private int $offset = 0;

    /**
     * @internal use Query::groupBy()
     *
     * @param class-string                                                   $class
     * @param \Closure(): array{string, list<mixed>, Plan, list<mixed>, int} $rows  the grouped statement
     */
    public function __construct(private readonly Database $db, private readonly string $class, private readonly \Closure $rows)
    {
    }

    /**
     * Keeps the groups whose result matches, `HAVING` in SQL: `where(fn(Sales $s) => $s->total > 100)`. The closure receives
     * the result built by groupBy(), and reads its properties or keys.
     *
     * @param \Closure(S): mixed $predicate receives the result of a group, returns a condition
     *
     * @return self<S>
     */
    public function where(\Closure $predicate): self
    {
        $g = clone $this;
        $g->wheres[] = $predicate;

        return $g;
    }

    /**
     * Orders the groups by their result: `orderBy(fn(Sales $s) => $s->total)`. Without it, and for equal results, the groups
     * are ordered by key.
     *
     * @param \Closure(S): mixed $key       receives the result of a group, returns the value to sort by
     * @param \SortDirection     $direction Ascending by default
     *
     * @return self<S>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $g = clone $this;
        $g->orders[] = [$key, $direction];

        return $g;
    }

    /**
     * Orders the groups by their result, largest first: `orderByDescending(fn(Sales $s) => $s->total)->take(10)` keeps the
     * ten best.
     *
     * @param \Closure(S): mixed $key receives the result of a group, returns the value to sort by
     *
     * @return self<S>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * Keeps the first groups only.
     *
     * @param int $count the number of groups
     *
     * @return self<S>
     */
    public function take(int $count): self
    {
        $g = clone $this;
        $g->limit = $count;

        return $g;
    }

    /**
     * Leaves out the first groups.
     *
     * @param int $count the number of groups to leave out
     *
     * @return self<S>
     */
    public function skip(int $count): self
    {
        $g = clone $this;
        $g->offset = $count;

        return $g;
    }

    /** Number of groups, after where(), take() and skip(). */
    public function count(): int
    {
        [$sql, $params] = $this->compile();

        return (int) ($this->db->fetchAll('SELECT COUNT(*) FROM ('.$sql.') s', $params)[0][0] ?? 0);
    }

    /**
     * The SQL of the grouped query and its parameters, without running it.
     *
     * @return array{0: string, 1: list<mixed>} the statement, and the values of its `?`
     */
    public function toSql(): array
    {
        [$sql, $params] = $this->compile();

        return [$sql, $params];
    }

    /**
     * Runs the query and returns the result of every group.
     *
     * @return list<S>
     */
    public function toList(): array
    {
        [$sql, $params, $plan, $slots] = $this->compile();
        /** @var list<S> $results */
        $results = Hydrator::project($this->db->iterate($sql, $params), $plan, $slots, $this->db->dialect);

        return $results;
    }

    /**
     * Runs the query and returns the result of the first group, or null when there is none.
     *
     * @return S|null
     */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /** @return array{string, list<mixed>, Plan, list<mixed>} */
    private function compile(): array
    {
        [$sql, $params, $plan, $slots, $keys] = ($this->rows)();
        $dialect = $this->db->dialect;
        $order = '';
        $isNamed = [] !== $this->wheres || [] !== $this->orders || $dialect instanceof Mysql;
        if ($isNamed) { // MySQL cannot set apart the null of a column given by its position
            // the results are named, so that each aggregate is written once, with its parameters
            $results = SqlTranslator::results($plan);
            $columns = $keys + \count(array_filter($plan['args'], static fn (array $argument) => 'c' === $argument[0] && $keys <= $argument[1]));
            $sql = 'SELECT * FROM '.$dialect->subquery($sql, 'g', array_map(static fn (int $i) => 'c'.$i, range(0, $columns - 1)));
            foreach ($this->wheres as $i => $predicate) {
                $sql .= 0 === $i ? ' WHERE ' : ' AND ';
                $this->render($predicate, 'where', $results, $sql, $params);
            }
            foreach ($this->orders as [$key, $direction]) {
                $value = '';
                $own = [];
                $this->render($key, 'order', $results, $value, $own);
                $order .= $dialect->sort($value, $own, \SortDirection::Descending === $direction, true, $params).', ';
            }
        }
        for ($i = 0; $i < $keys; ++$i) {
            $order .= (0 === $i ? '' : ', ').$dialect->sort($isNamed ? "g.c$i" : (string) ($i + 1), [], false, true, $params);
        }
        $sql .= ' ORDER BY '.$order.$dialect->page($this->limit, $this->offset);

        return [$sql, $params, $plan, $slots];
    }

    /**
     * @param 'where'|'order'                                      $purpose
     * @param array<int|string, array{sql: string, type: ?string}> $results
     * @param list<mixed>                                          $params
     */
    private function render(\Closure $closure, string $purpose, array $results, string &$sql, array &$params): void
    {
        [$artifact, $values] = $this->db->compile($closure, $purpose, $this->class, $results, 'where' === $purpose ? $this->wheres : array_column($this->orders, 0));
        $this->db->renderer->render($artifact['parts'], $values, $sql, $params);
    }
}
