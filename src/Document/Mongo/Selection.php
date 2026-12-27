<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Cursor;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\InvalidCursorException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\Node;
use Eyrie\Page;
use MongoDB\BSON\Document;
use MongoDB\BSON\Javascript;
use MongoDB\BSON\Regex;
use MongoDB\Driver\CursorInterface;
use MongoDB\Driver\Exception\UnexpectedValueException;

/**
 * The conditions, the order, the limits and the projection of a query, as the stages of an aggregation.
 *
 * @phpstan-import-type Compiled from MongoLanguage
 * @phpstan-import-type Plan from MongoLanguage
 *
 * @internal
 */
final class Selection
{
    /** Number of results that a `foreach` reads at once. */
    public const int BATCH = 1000;

    /** @var list<\Closure|array{Node, list<mixed>}> closures, or expressions built from a path with their values */
    public array $wheres = [];
    /** @var list<array{\Closure|Node, \SortDirection}> */
    public array $orders = [];
    public ?int $limit = null;
    public int $offset = 0;
    public ?\Closure $projection = null;
    public bool $isDistinct = false;
    /** The documents of a #[SoftDelete]: false for the ones not deleted, true for the deleted ones, null for both. */
    public ?bool $deleted = false;

    /**
     * @param class-string               $class
     * @param (\Closure(): Source)|null  $from     what it reads instead of the documents
     * @param list<array<string, mixed>> $pipeline the stages that give the documents, see DocumentStore::fromPipeline()
     */
    public function __construct(private readonly DocumentStore $store, private readonly string $class, private readonly ?\Closure $from = null, private readonly array $pipeline = [])
    {
    }

    /**
     * @param 'where'|'order'|'select'|'update'|'group' $purpose
     * @param array<mixed>                              $siblings
     *
     * @return array{Compiled, list<mixed>} translation, captured values
     */
    private function compile(\Closure $closure, string $purpose, Source $source, array $siblings = []): array
    {
        [$compiled, $values] = $this->store->compiler->compile($closure, $purpose, $this->class, $source->context, $siblings);

        return [$compiled, $values];
    }

    private function translator(): MongoTranslator
    {
        return MongoTranslator::of(DocumentMetadata::for($this->class));
    }

    private function source(): Source
    {
        return null === $this->from ? new Source($this->pipeline) : ($this->from)();
    }

    /**
     * The conditions, and the ones that a document must match to have an element that does: an index finds it by them.
     *
     * @return array{array<mixed>, array<mixed>} each one empty when every document matches
     */
    private function match(Source $source): array
    {
        $conditions = $before = [];
        foreach ($this->wheres as $where) {
            [$compiled, $values] = $where instanceof \Closure
                ? $this->compile($where, 'where', $source, $this->wheres)
                : [['condition' => $this->translator()->predicate($where[0])], $where[1]];
            $condition = MongoRenderer::condition($compiled['condition'] ?? null, $values);
            if (null !== $condition) {
                $conditions[] = $condition;
            }
            $condition = MongoRenderer::condition($compiled['before'] ?? true, $values);
            if (null !== $condition) {
                $before[] = $condition;
            }
        }
        if (null === $this->from) {
            array_push($conditions, ...$this->store->conditions($this->class, $this->deleted));
        }

        return [self::all($conditions), self::all($before)];
    }

    /**
     * @param list<array<mixed>> $conditions
     *
     * @return array<mixed>
     */
    private static function all(array $conditions): array
    {
        return 1 < \count($conditions) ? ['$and' => $conditions] : $conditions[0] ?? [];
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
        if ([] !== $this->pipeline) {
            throw new LogicException("$method() cannot follow fromPipeline(): read the keys first, then choose the documents with in_array()");
        }

        return $this->match($this->source())[0];
    }

    public function update(\Closure $values): int
    {
        [$compiled, $captured] = $this->compile($values, 'update', $this->source());

        return $this->store->connection->update(DocumentMetadata::for($this->class)->collection, [['q' => $this->target('update'), 'u' => [['$set' => MongoRenderer::render($compiled['set'] ?? null, $captured)]], 'multi' => true]])->getMatchedCount();
    }

    public function softDelete(): int
    {
        $meta = DocumentMetadata::for($this->class);
        $property = $meta->softDelete ?? throw new LogicException("{$this->class} has no #[SoftDelete]: delete() deletes its documents");
        $set = [$meta->fields[$property]->stored => ['$literal' => DocumentHydrator::value(new \DateTimeImmutable())]];
        if (null !== $meta->version) {
            $version = $meta->fields[$meta->version]->stored;
            $set[$version] = ['$add' => ['$'.$version, 1]]; // the documents loaded before are stale
        }

        return $this->store->connection->update($meta->collection, [['q' => $this->target('softDelete'), 'u' => [['$set' => $set]], 'multi' => true]])->getMatchedCount();
    }

    public function delete(): int
    {
        return $this->store->connection->delete(DocumentMetadata::for($this->class)->collection, $this->target('delete'), false);
    }

    /**
     * The stages that choose the results, before the projection.
     *
     * @param bool $sorted false to leave out an order that does not change the result
     *
     * @return list<array<string, mixed>>
     */
    public function stages(Source $source, bool $sorted = true): array
    {
        return [...$this->chosen($source), ...($sorted || null !== $this->limit || 0 !== $this->offset ? $this->sort($source) : []), ...$this->limits()];
    }

    /** @return list<array<string, mixed>> */
    private function chosen(Source $source): array
    {
        [$condition, $before] = $this->match($source);

        return [...$source->stages, ...([] === $before ? [] : [['$match' => $before]]), ...$source->then, ...([] === $condition ? [] : [['$match' => $condition]])];
    }

    /** @return list<array<string, mixed>> */
    private function limits(): array
    {
        $stages = 0 === $this->offset ? [] : [['$skip' => $this->offset]];
        if (null !== $this->limit) {
            $stages[] = 0 < $this->limit ? ['$limit' => $this->limit] : ['$match' => MongoRenderer::NONE];
        }

        return $stages;
    }

    /**
     * The keys of the order: fields, or computed values with the name that `$sort` reads.
     *
     * @return array{array<string, mixed>, array<string, int>}
     */
    private function keys(Source $source): array
    {
        $computed = $sort = [];
        foreach ($this->orders as [$key, $direction]) {
            [$compiled, $values] = $key instanceof \Closure ? $this->compile($key, 'order', $source, array_column($this->orders, 0)) : [$this->translator()->order($key), []];
            $field = $compiled['path'] ?? null;
            if (null === $field) {
                $field = '__order'.\count($computed);
                $computed[$field] = MongoRenderer::render($compiled['value'] ?? null, $values);
            }
            $sort[$field] ??= \SortDirection::Descending === $direction ? -1 : 1;
        }

        return [$computed, $sort + $source->sort];
    }

    /** @return list<array<string, mixed>> */
    private function sort(Source $source): array
    {
        [$computed, $sort] = $this->keys($source);

        return match (true) {
            [] === $sort => [],
            [] === $computed => [['$sort' => $sort]],
            default => [['$set' => $computed], ['$sort' => $sort], ['$unset' => array_keys($computed)]],
        };
    }

    /**
     * What the server computes for each result, null for whole documents and for the groups, and how to build it.
     *
     * @return array{array<mixed>|null, Plan|null, list<mixed>}
     */
    private function projection(Source $source): array
    {
        if (null !== $this->projection) {
            [$compiled, $values] = $this->compile($this->projection, 'select', $source);
            $plan = $compiled['plan'] ?? null;
            if (FieldType::REFERENCE === ($plan['args'][0][2][3][0] ?? null)) {
                throw new UntranslatableExpression('A list of references cannot be selected: load it with include()');
            }
            $fields = MongoRenderer::render($compiled['fields'] ?? [], $values);

            return [\is_array($fields) ? $fields : [], $plan, $values];
        }
        if (null === $source->plan && null !== $source->context) {
            throw new UntranslatableExpression('The elements are references to documents: select their key, or load them with include()');
        }

        return [isset($source->context[MongoLanguage::ELEMENT]) ? ['c0' => '$'.MongoLanguage::ELEMENT] : null, $source->plan, $source->values];
    }

    /**
     * The whole query, and how to build its results: from the fields `c0`, `c1`..., or null for documents.
     *
     * @return array{list<array<string, mixed>>, Plan|null, list<mixed>}
     */
    public function query(): array
    {
        $source = $this->source();
        [$fields, $plan, $values] = $this->projection($source);

        return [match (true) {
            null === $fields => $this->stages($source),
            $this->isDistinct => $this->distinct($source, $fields),
            default => [...$this->stages($source), ['$project' => ['_id' => [] === $fields ? 1 : 0] + $fields]],
        }, $plan, $values];
    }

    /**
     * See DocumentQuery::page().
     *
     * @param \Closure(list<array<string, mixed>>): list<object> $build
     *
     * @return Page<mixed>
     */
    public function page(int $size, ?string $cursor, \Closure $build): Page
    {
        if ($size < 1) {
            throw new InvalidArgumentException('A page has at least one row');
        }
        if (null !== $this->limit || 0 !== $this->offset || $this->isDistinct) {
            throw new LogicException('A page cannot follow take(), skip() or distinct()');
        }
        $source = $this->source();
        [$computed, $sort] = $this->keys($source);
        $sort += ['_id' => 1];
        $order = substr(hash('xxh128', serialize([$this->class, $computed, $sort])), 0, 16);
        [$position, $isBackward] = null === $cursor ? [null, false] : Cursor::decode($cursor, $order);
        $sort = $isBackward ? array_map(static fn (int $direction) => -$direction, $sort) : $sort;
        $after = null === $position ? [] : [['$match' => self::after($sort, self::position($position[0] ?? null, \count($sort)))]];
        [$fields, $plan, $values] = $this->projection($source);
        $keys = ['__position' => array_map(static fn (string $field) => ['$ifNull' => ['$'.$field, null]], array_keys($sort))];
        $rows = $this->rows([
            ...$this->chosen($source),
            ...([] === $computed ? [] : [['$set' => $computed]]),
            ...$after,
            ['$sort' => $sort],
            ['$limit' => $size + 1],
            null === $fields ? ['$set' => $keys] : ['$project' => ['_id' => 0] + $fields + $keys],
        ]);
        $hasMore = \count($rows) > $size;
        $rows = \array_slice($rows, 0, $size);
        $rows = $isBackward ? array_reverse($rows) : $rows;
        $items = self::build($rows, $plan, $values, $build);
        if ([] === $items) {
            return new Page([], null, null);
        }
        $cursor = static fn (array $row, bool $backward): string => Cursor::encode($order, [Document::fromPHP(['v' => $row['__position']])->toCanonicalExtendedJSON()], $backward);

        // the page that led to this one exists in the other direction
        return new Page(
            $items,
            $isBackward || $hasMore ? $cursor($rows[\count($rows) - 1], false) : null,
            ($isBackward ? $hasMore : null !== $position) ? $cursor($rows[0], true) : null,
        );
    }

    /**
     * The sorted values of a cursor, which a client can change: they are only compared.
     *
     * @return list<mixed>
     */
    private static function position(mixed $json, int $count): array
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = Document::fromJSON(\is_string($json) ? $json : '')->toPHP(['root' => 'array', 'document' => 'array', 'array' => 'array']);
        } catch (UnexpectedValueException $e) {
            throw new InvalidCursorException($e);
        }
        $values = $decoded['v'] ?? null;
        if (!\is_array($values) || $count !== \count($values) || array_any($values, static fn (mixed $value) => $value instanceof Regex || $value instanceof Javascript)) {
            throw new InvalidCursorException();
        }

        return array_values($values);
    }

    /**
     * The results after a position: MongoDB sorts null before everything.
     *
     * @param non-empty-array<string, int> $sort
     * @param list<mixed>                  $position
     *
     * @return array<mixed>
     */
    private static function after(array $sort, array $position): array
    {
        $after = $equal = [];
        foreach (array_keys($sort) as $i => $field) {
            $value = $position[$i];
            if (1 === $sort[$field]) {
                $after[] = $equal + [$field => null === $value ? ['$ne' => null] : ['$gt' => $value]];
            } elseif (null !== $value) {
                $after[] = $equal + [$field => ['$lt' => $value]];
                if ('_id' !== $field) {
                    $after[] = $equal + [$field => ['$eq' => null]];
                }
            }
            $equal[$field] = ['$eq' => $value];
        }

        return 1 === \count($after) ? $after[0] : ['$or' => $after];
    }

    /**
     * The first one of the equal results, in the order of the query.
     *
     * @param array<mixed> $fields
     *
     * @return list<array<string, mixed>>
     */
    private function distinct(Source $source, array $fields): array
    {
        [$computed, $sort] = $this->keys($source);
        $first = $order = [];
        foreach ($sort as $field => $direction) {
            $name = '__order'.\count($order);
            $first[$name] = ['$first' => isset($computed[$field]) ? $computed[$field] : '$'.$field];
            $order[$name] = $direction;
        }

        return [
            ...$this->chosen($source),
            ...([] === $sort ? [] : [...([] === $computed ? [] : [['$set' => $computed]]), ['$sort' => $sort]]),
            // a missing field and a null are the same value
            ['$group' => ['_id' => [] === $fields ? null : array_map(static fn (mixed $value) => ['$ifNull' => [$value, null]], $fields)] + $first],
            ...([] === $order ? [] : [['$sort' => $order]]),
            ...$this->limits(),
            ...([] === $fields ? [] : [['$replaceWith' => '$_id']]),
        ];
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

    /**
     * The results of a query that has a plan, or the documents that `$build` makes from their rows.
     *
     * @param (\Closure(list<array<string, mixed>>): list<object>)|null $build
     *
     * @return list<mixed>
     */
    public function results(?\Closure $build = null): array
    {
        [$stages, $plan, $values] = $this->query();

        return self::build($this->rows($stages), $plan, $values, $build);
    }

    /**
     * The same as results(), by batches.
     *
     * @param (\Closure(list<array<string, mixed>>): list<object>)|null $build
     *
     * @return \Generator<int, mixed>
     */
    public function iterate(?\Closure $build = null): \Generator
    {
        [$stages, $plan, $values] = $this->query();
        $i = 0;
        /** @var list<array<string, mixed>> $rows see Connection::TYPES */
        $rows = [];
        /** @var array<string, mixed> $row */
        foreach ($this->run($stages, self::BATCH) as $row) {
            $rows[] = $row;
            if (self::BATCH === \count($rows)) {
                foreach (self::build($rows, $plan, $values, $build) as $result) {
                    yield $i++ => $result;
                }
                $rows = [];
            }
        }
        foreach (self::build($rows, $plan, $values, $build) as $result) {
            yield $i++ => $result;
        }
    }

    /**
     * @param list<array<string, mixed>>                                $rows
     * @param Plan|null                                                 $plan
     * @param list<mixed>                                               $values
     * @param (\Closure(list<array<string, mixed>>): list<object>)|null $build
     *
     * @return list<mixed>
     */
    private static function build(array $rows, ?array $plan, array $values, ?\Closure $build): array
    {
        return match (true) {
            null !== $plan => DocumentHydrator::project($rows, $plan, $values),
            null !== $build => $build($rows),
            default => throw new LogicException('A query builds documents or has a plan'),
        };
    }

    /** @return list<mixed>|null the keys of the chosen documents, null when they are projected */
    public function keysOfDocuments(): ?array
    {
        return null !== $this->projection ? null : array_column($this->rows([...$this->stages($this->source()), ['$project' => ['_id' => 1]]]), '_id');
    }

    public function count(): int
    {
        $count = $this->rows([...($this->isDistinct ? $this->query()[0] : $this->stages($this->source(), false)), ['$count' => 'n']])[0]['n'] ?? 0;

        return \is_int($count) ? $count : 0;
    }

    public function any(): bool
    {
        return [] !== $this->rows([...$this->stages($this->source(), false), ['$limit' => 1], ['$project' => ['_id' => 1]]]);
    }

    /**
     * An aggregate over the value of each result, null when there is none.
     *
     * @param '$sum'|'$avg'|'$min'|'$max' $operator
     */
    public function aggregate(string $operator, \Closure $selector): mixed
    {
        if ($this->isDistinct) {
            throw new LogicException('distinct() is for the results of the query: an aggregate reads all of them');
        }
        $source = $this->source();
        [$compiled, $values] = $this->compile($selector, 'select', $source);
        $argument = $compiled['plan']['args'][0] ?? null;
        if ('scalar' !== ($compiled['plan']['shape'] ?? null) || 'field' !== ($argument[0] ?? null)) {
            throw new LogicException('An aggregate needs a single value, such as fn(Order $o) => $o->total');
        }
        $type = MongoTranslator::aggregated(['$sum' => 'sum', '$avg' => 'avg', '$min' => 'min', '$max' => 'max'][$operator], null === $argument[2] ? null : FieldType::import($argument[2]))?->optional();
        $value = MongoRenderer::render($compiled['fields'][$argument[1]] ?? null, $values);
        $result = $this->rows([...$this->stages($source, false), ['$group' => ['_id' => null, 'value' => [$operator => $value]]]])[0]['value'] ?? null;

        return DocumentHydrator::read($result, $type ?? FieldType::value('mixed'));
    }

    /** The elements of a list of each document, as the source of another selection. */
    public function elements(\Closure $list): Source
    {
        if ($this->isDistinct) {
            throw new LogicException('distinct() goes after elements(): it applies to them');
        }
        $source = $this->source();
        [$compiled, $values] = $this->compile($list, 'select', $source);
        $argument = $compiled['plan']['args'][0] ?? null;
        $element = 'scalar' === ($compiled['plan']['shape'] ?? null) && 'field' === ($argument[0] ?? null) && null !== $argument[2] ? FieldType::import($argument[2])->element : null;
        if (null === $element) {
            throw new UntranslatableExpression('elements() needs a list with #[ListOf], such as fn(Order $o) => $o->lines');
        }
        $path = $compiled['path'] ?? null;

        return new Source(
            $this->stages($source), // the elements come in the order of their documents
            [['$set' => [MongoLanguage::ELEMENT => MongoRenderer::render($compiled['fields']['c0'] ?? null, $values)]], ['$unwind' => '$'.MongoLanguage::ELEMENT]],
            [MongoLanguage::ELEMENT => ['type' => $element->export(), 'path' => $path]],
            plan: FieldType::REFERENCE === $element->kind ? null : ['shape' => 'scalar', 'class' => null, 'args' => [['field', 'c0', $element->export()]]],
        );
    }

    /** The groups of the results, as the source of another selection. */
    public function groups(\Closure $key, \Closure $result): Source
    {
        if ([] !== $this->orders || null !== $this->limit || 0 !== $this->offset) {
            throw new LogicException('orderBy(), take() and skip() go after groupBy(): they apply to the groups');
        }
        if ($this->isDistinct) {
            throw new LogicException('distinct() cannot be used with groupBy()');
        }
        $source = $this->source();
        [$keys, $keyValues] = $this->compile($key, 'select', $source);
        [$results, $values] = $this->compile($result, 'group', $source);
        $id = $project = $sort = [];
        foreach ($keys['fields'] ?? [] as $name => $value) {
            $name = 'k'.substr($name, 1);
            $id[$name] = ['$ifNull' => [MongoRenderer::render($value, $keyValues), null]]; // a missing field and a null are one group
            $project[$name] = '$_id.'.$name;
            $sort['_id.'.$name] = 1;
        }
        $accumulators = MongoRenderer::render($results['accumulators'] ?? [], $values);
        $fields = MongoRenderer::render($results['fields'] ?? [], $values);

        return new Source(
            $this->stages($source, false),
            [['$group' => ['_id' => $id] + (\is_array($accumulators) ? $accumulators : [])], ['$project' => $project + (\is_array($fields) ? $fields : [])]],
            MongoLanguage::results($keys, $results),
            sort: $sort,
            plan: MongoLanguage::grouped($keys, $results),
            values: $values,
        );
    }
}
