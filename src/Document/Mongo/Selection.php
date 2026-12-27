<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\Node;
use MongoDB\Driver\CursorInterface;

/**
 * The conditions, the order and the limits of a query, as the stages of an aggregation.
 *
 * @phpstan-import-type Compiled from MongoLanguage
 *
 * @internal
 */
final class Selection
{
    /** @var list<\Closure|array{Node, list<mixed>}> closures, or expressions built from a path with their values */
    public array $wheres = [];
    /** @var list<array{\Closure|Node, \SortDirection}> */
    public array $orders = [];
    public ?int $limit = null;
    public int $offset = 0;

    /** @param class-string $class */
    public function __construct(private readonly DocumentStore $store, private readonly string $class)
    {
    }

    /**
     * @param 'where'|'order'|'select'|'update' $purpose
     * @param array<mixed>                      $siblings
     *
     * @return array{Compiled, list<mixed>} translation, captured values
     */
    private function compile(\Closure $closure, string $purpose, array $siblings = []): array
    {
        [$compiled, $values] = $this->store->compiler->compile($closure, $purpose, $this->class, null, $siblings);

        return [$compiled, $values];
    }

    private function translator(): MongoTranslator
    {
        return MongoTranslator::of(DocumentMetadata::for($this->class));
    }

    /**
     * The condition that chooses the documents, empty for all of them.
     *
     * @return array<mixed>
     */
    private function match(): array
    {
        $conditions = [];
        foreach ($this->wheres as $where) {
            [$compiled, $values] = $where instanceof \Closure
                ? $this->compile($where, 'where', $this->wheres)
                : [['condition' => $this->translator()->predicate($where[0])], $where[1]];
            $condition = MongoRenderer::condition($compiled['condition'] ?? null, $values);
            if (null !== $condition) {
                $conditions[] = $condition;
            }
        }

        return match (\count($conditions)) {
            0 => [],
            1 => $conditions[0],
            default => ['$and' => $conditions],
        };
    }

    /**
     * The condition of a write, which changes every document that it chooses.
     *
     * @return array<mixed>
     */
    private function target(string $method): array
    {
        if (null !== $this->limit || 0 !== $this->offset) {
            throw new LogicException("$method() changes every matching document: MongoDB cannot limit it, choose them with where()");
        }

        return $this->match();
    }

    public function update(\Closure $values): int
    {
        [$compiled, $captured] = $this->compile($values, 'update');

        return $this->store->connection->update(DocumentMetadata::for($this->class)->collection, [['q' => $this->target('update'), 'u' => [['$set' => MongoRenderer::render($compiled['set'] ?? null, $captured)]], 'multi' => true]])->getMatchedCount();
    }

    public function delete(): int
    {
        return $this->store->connection->delete(DocumentMetadata::for($this->class)->collection, $this->target('delete'), false);
    }

    /**
     * The stages that choose the documents.
     *
     * @param bool $sorted false to leave out an order that does not change the result
     *
     * @return list<array<string, mixed>>
     */
    public function stages(bool $sorted = true): array
    {
        $condition = $this->match();
        $stages = [] === $condition ? [] : [['$match' => $condition]];
        if ($sorted || null !== $this->limit || 0 !== $this->offset) {
            array_push($stages, ...$this->sort());
        }
        if (0 !== $this->offset) {
            $stages[] = ['$skip' => $this->offset];
        }
        if (null !== $this->limit) {
            $stages[] = 0 < $this->limit ? ['$limit' => $this->limit] : ['$match' => MongoRenderer::NONE];
        }

        return $stages;
    }

    /** @return list<array<string, mixed>> */
    private function sort(): array
    {
        $computed = $sort = [];
        foreach ($this->orders as [$key, $direction]) {
            [$compiled, $values] = $key instanceof \Closure ? $this->compile($key, 'order', array_column($this->orders, 0)) : [$this->translator()->order($key), []];
            $field = $compiled['path'] ?? null;
            if (null === $field) {
                $field = '__order'.\count($computed);
                $computed[$field] = MongoRenderer::render($compiled['value'] ?? null, $values);
            }
            $sort[$field] ??= \SortDirection::Descending === $direction ? -1 : 1;
        }

        return match (true) {
            [] === $sort => [],
            [] === $computed => [['$sort' => $sort]],
            default => [['$set' => $computed], ['$sort' => $sort], ['$unset' => array_keys($computed)]],
        };
    }

    /** @param list<array<string, mixed>> $stages */
    public function run(array $stages, ?int $batch = null): CursorInterface
    {
        return $this->store->connection->aggregate(DocumentMetadata::for($this->class)->collection, $stages, $batch);
    }

    /**
     * @param list<array<string, mixed>> $stages
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $stages): array
    {
        /** @var list<array<string, mixed>> $rows see Connection::TYPES */
        $rows = $this->run($stages)->toArray();

        return $rows;
    }

    public function count(): int
    {
        $count = $this->rows([...$this->stages(false), ['$count' => 'n']])[0]['n'] ?? 0;

        return \is_int($count) ? $count : 0;
    }

    public function any(): bool
    {
        return [] !== $this->rows([...$this->stages(false), ['$limit' => 1], ['$project' => ['_id' => 1]]]);
    }

    /**
     * An aggregate over the value of each document, null when there is none.
     *
     * @param '$sum'|'$avg'|'$min'|'$max' $operator
     */
    public function aggregate(string $operator, \Closure $selector): mixed
    {
        [$compiled, $values] = $this->compile($selector, 'select');
        $argument = $compiled['plan']['args'][0] ?? null;
        if ('scalar' !== ($compiled['plan']['shape'] ?? null) || 'field' !== ($argument[0] ?? null)) {
            throw new LogicException('An aggregate needs a single value, such as fn(Order $o) => $o->total');
        }
        $type = null === $argument[1] ? null : FieldType::import($argument[1])->optional();
        if (null !== $type && (FieldType::VALUE !== $type->kind || !$type->isNumber() && ('$sum' === $operator || '$avg' === $operator))) {
            throw new UntranslatableExpression(\sprintf('MongoDB cannot compute the %s of a %s', trim($operator, '$'), FieldType::VALUE === $type->kind ? $type->class : $type->kind));
        }
        $value = MongoRenderer::render($compiled['fields']['c0'] ?? null, $values);
        $result = $this->rows([...$this->stages(false), ['$group' => ['_id' => null, 'value' => [$operator => $value]]]])[0]['value'] ?? null;

        return null === $type || '$avg' === $operator ? $result : DocumentHydrator::read($result, $type);
    }
}
