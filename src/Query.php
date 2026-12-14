<?php

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Sql\Renderer;

/**
 * Immutable LINQ-style query: every operator returns a new instance.
 *
 * @template T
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

    /** @param class-string $class */
    public function __construct(
        private readonly Database $db,
        private readonly string $class,
    ) {}

    /** @return self<T> */
    public function where(\Closure $predicate): self
    {
        $q = clone $this;
        $q->wheres[] = $predicate;
        return $q;
    }

    /** @return self<T> */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->orders[] = [$key, $direction];
        return $q;
    }

    /** @return self<T> */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * @template R
     * @param \Closure(mixed): R $projection
     * @return self<R>
     */
    public function select(\Closure $projection): self
    {
        $q = clone $this;
        $q->projection = $projection;
        return $q;
    }

    /** @return self<T> */
    public function take(int $count): self
    {
        $q = clone $this;
        $q->limit = $count;
        return $q;
    }

    /** @return self<T> */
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

    /** @return list<T> */
    public function toList(): array
    {
        [$sql, $params, $plan, $slots] = $this->compile();
        $rows = $this->db->fetchAll($sql, $params);

        return $plan === null ? array_map(Hydrator::for($this->class), $rows) : $this->materialize($rows, $plan, $slots);
    }

    /** @return T|null */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /** @return array{0: string, 1: list<mixed>, 2: ?array<string, mixed>, 3: list<mixed>} */
    private function compile(): array
    {
        $meta = Metadata::for($this->class);
        $compiler = $this->db->compiler;
        $sql = 'SELECT ';
        $params = $slots = [];
        $plan = null;

        if ($this->projection !== null) {
            [$artifact, $slots] = $compiler->compile($this->projection, 'select', $this->class);
            Renderer::render($artifact['parts'], $slots, $sql, $params);
            $plan = $artifact['plan'];
        } else {
            $sql .= implode(', ', array_map(static fn($f) => 't0."' . $f['column'] . '"', $meta->fields));
        }
        $sql .= ' FROM "' . $meta->table . '" t0';

        foreach ($this->wheres as $i => $where) {
            $sql .= $i === 0 ? ' WHERE ' : ' AND ';
            [$artifact, $values] = $compiler->compile($where, 'where', $this->class);
            Renderer::render($artifact['parts'], $values, $sql, $params);
        }
        foreach ($this->orders as $i => [$key, $direction]) {
            $sql .= $i === 0 ? ' ORDER BY ' : ', ';
            [$artifact, $values] = $compiler->compile($key, 'order', $this->class);
            Renderer::render($artifact['parts'], $values, $sql, $params);
            $sql .= $direction === \SortDirection::Descending ? ' DESC' : ' ASC';
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }
        if ($this->offset > 0) {
            $sql .= ' OFFSET ' . $this->offset;
        }

        return [$sql, $params, $plan, $slots];
    }

    /**
     * @param list<list<mixed>> $rows
     * @param array{shape: string, class: ?class-string, args: array<int|string, array<mixed>>} $plan
     * @param list<mixed> $slots
     * @return list<mixed>
     */
    private function materialize(array $rows, array $plan, array $slots): array
    {
        $meta = Metadata::for($this->class);
        $out = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $key => $arg) {
                $values[$key] = match (true) {
                    $arg[0] === 'v' => $slots[$arg[1]],
                    $arg[2] !== null => Converter::fromDb($row[$arg[1]], $meta->fields[$arg[2]]['type']),
                    default => $row[$arg[1]],
                };
            }
            $out[] = match ($plan['shape']) {
                'new' => new $plan['class'](...$values),
                'array' => $values,
                default => $values[0],
            };
        }
        return $out;
    }
}
