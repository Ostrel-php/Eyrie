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
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use MongoDB\BSON\Document;

/**
 * Loads the references of documents: one query for each property of include(), whatever the number of documents.
 *
 * @internal
 */
final readonly class Includer
{
    /** Number of keys sent in a query, far from the largest command that MongoDB accepts. */
    private const int KEYS = 10_000;

    public function __construct(private DocumentStore $store)
    {
    }

    /**
     * Adds a call of include() to the tree.
     *
     * @param class-string                    $class
     * @param non-empty-list<\Closure|string> $steps       closures, or the names of properties
     * @param list<\Closure>                  $navigations every closure of include(), to tell apart the ones of a line
     */
    public function add(Inclusion $tree, string $class, array $steps, array $navigations): void
    {
        [$compiled, $values] = $steps[0] instanceof \Closure ? $this->store->compiler->compile($steps[0], 'include', $class, null, $navigations) : [['paths' => [[$steps[0]]]], []];
        $paths = $compiled['paths'] ?? [];
        $then = \array_slice($steps, 1);
        if ([] !== $then && 1 !== \count($paths)) {
            throw new LogicException('include() can only continue from a single path: call it once for each path');
        }
        foreach ($paths as $position => $path) {
            [$node, $current] = [$tree, $class];
            foreach ($path as $i => $property) {
                $relation = DocumentMetadata::for($current)->relation($property);
                if ($relation['many'] && $i !== array_key_last($path)) {
                    throw new LogicException("{$current}::\${$property} is a collection: continue from its documents with a second closure, include(fn(...) => ...->{$property}, fn(...) => ...)");
                }
                $node = $node->next[$property] ??= new Inclusion();
                $current = $relation['target'];
            }
            $condition = MongoRenderer::condition($compiled['filters'][$position] ?? true, $values);
            if (null !== $condition) {
                $node->conditions[] = $condition;
            }
            if ([] !== $then) {
                $this->add($node, $current, $then, $navigations);
            }
        }
    }

    /**
     * @param class-string               $class
     * @param list<object>               $documents
     * @param list<array<string, mixed>> $rows      what each one was read from, which has the keys of its references
     */
    public function load(string $class, array $documents, array $rows, Inclusion $tree): void
    {
        if ([] === $documents) {
            return;
        }
        $meta = DocumentMetadata::for($class);
        foreach ($tree->next as $property => $node) {
            $relation = $meta->relation($property);
            match (true) {
                null !== $relation['by'] => $this->collect($meta, $property, $relation['by'], $documents, $rows, $node),
                $relation['many'] => $this->lists($meta, $property, $relation['target'], $documents, $rows, $node),
                default => $this->references($meta, $property, $relation['target'], $documents, $rows, $node),
            };
        }
    }

    /**
     * @param class-string               $target
     * @param list<object>               $documents
     * @param list<array<string, mixed>> $rows
     */
    private function references(DocumentMetadata $meta, string $property, string $target, array $documents, array $rows, Inclusion $node): void
    {
        $field = $meta->fields[$property];
        $keys = array_map(static fn (array $row) => $row[$field->stored] ?? null, $rows);
        $found = $this->byKey($target, $keys, $node, null);
        foreach ($documents as $i => $document) {
            $reference = null === $keys[$i] ? null : $found[self::name($keys[$i])] ?? null;
            if (null === $reference && !$field->type->nullable) {
                throw new LogicException(\sprintf('%s::$%s cannot be null, and its %s is missing: it was deleted, or the query cannot read it', $meta->class, $property, $target));
            }
            Hydrator::assign($document, $property, $reference);
            if (null === $reference && null !== $keys[$i]) {
                Hydrator::hide($document, $property);
            }
        }
    }

    /**
     * The lists of references, in their order.
     *
     * @param class-string               $target
     * @param list<object>               $documents
     * @param list<array<string, mixed>> $rows
     */
    private function lists(DocumentMetadata $meta, string $property, string $target, array $documents, array $rows, Inclusion $node): void
    {
        $field = $meta->fields[$property];
        $keys = array_map(static fn (array $row) => \is_array($row[$field->stored] ?? null) ? array_values($row[$field->stored]) : null, $rows);
        $found = $this->byKey($target, array_merge(...array_map(static fn (?array $list) => $list ?? [], $keys)), $node, false);
        foreach ($documents as $i => $document) {
            if (null === $keys[$i]) {
                Hydrator::assign($document, $property, $field->type->nullable ? null : throw new MappingException("{$meta->class}::\${$property} holds no list"));
                continue;
            }
            $list = array_values(array_filter(array_map(static fn (mixed $key) => $found[self::name($key)] ?? null, $keys[$i])));
            Hydrator::assign($document, $property, $list);
            if (\count($list) !== \count($keys[$i])) {
                DocumentHydrator::shorten($document, $property, $list);
            }
        }
    }

    /**
     * The documents that refer to each one: #[ReferencedBy].
     *
     * @param array{target: class-string, mappedBy: string, single: bool, orderBy: array<string, bool>, indexBy: ?string} $by
     * @param list<object>                                                                                                $documents
     * @param list<array<string, mixed>>                                                                                  $rows
     */
    private function collect(DocumentMetadata $meta, string $property, array $by, array $documents, array $rows, Inclusion $node): void
    {
        $target = DocumentMetadata::for($by['target']);
        $field = $target->fields[$by['mappedBy']] ?? null;
        if (null === $field || ($field->type->element ?? $field->type)->class !== $meta->class) {
            throw new MappingException("{$meta->class}::\${$property}: {$target->class}::\${$by['mappedBy']} does not refer to {$meta->class}");
        }
        $sort = [];
        foreach ($by['orderBy'] as $path => $isDescending) {
            $sort[$target->path($path)] = $isDescending ? -1 : 1;
        }
        $children = [];
        foreach ($this->find($by['target'], $field->stored, array_column($rows, '_id'), $node, false, $sort + ['_id' => 1]) as [$row, $child]) {
            $owners = $row[$field->stored];
            foreach (\is_array($owners) ? array_unique(array_map(self::name(...), $owners)) : [self::name($owners)] as $owner) {
                $children[$owner][] = $child;
            }
        }
        foreach ($documents as $i => $document) {
            $collection = $children[self::name($rows[$i]['_id'])] ?? [];
            if ($by['single'] && 1 < \count($collection)) {
                throw new LogicException("{$meta->class}::\${$property} is a single document, and several {$target->class} refer to the same one");
            }
            Hydrator::assign($document, $property, match (true) {
                $by['single'] => $collection[0] ?? null,
                null !== $by['indexBy'] => Hydrator::indexed($collection, $by['indexBy'], $meta->class, $property),
                default => $collection,
            });
        }
    }

    /**
     * @param class-string $target
     * @param list<mixed>  $keys
     * @param bool|null    $deleted see find()
     *
     * @return array<string, object>
     */
    private function byKey(string $target, array $keys, Inclusion $node, ?bool $deleted): array
    {
        $found = [];
        foreach ($this->find($target, '_id', $keys, $node, $deleted) as [$row, $document]) {
            $found[self::name($row['_id'])] = $document;
        }

        return $found;
    }

    /**
     * The documents that have one of the values in a field, with their own references.
     *
     * @param class-string       $class
     * @param list<mixed>        $values
     * @param bool|null          $deleted false to leave out the deleted documents, as in the collections; a single reference keeps them
     * @param array<string, int> $sort
     *
     * @return \Generator<int, array{array<string, mixed>, object}>
     */
    private function find(string $class, string $field, array $values, Inclusion $node, ?bool $deleted, array $sort = []): \Generator
    {
        $visible = [...$node->conditions, ...$this->store->conditions($class, $deleted)];
        $unique = [];
        foreach ($values as $value) {
            if (null !== $value) {
                $unique[self::name($value)] = $value;
            }
        }
        foreach (array_chunk(array_values($unique), self::KEYS) as $chunk) {
            $conditions = [[$field => ['$in' => $chunk]], ...$visible];
            $stages = [['$match' => 1 === \count($conditions) ? $conditions[0] : ['$and' => $conditions]]];
            if ([] !== $sort) {
                $stages[] = ['$sort' => $sort];
            }
            /** @var list<array<string, mixed>> $rows see Connection::TYPES */
            $rows = $this->store->connection->aggregate(DocumentMetadata::for($class)->collection, $stages)->toArray();
            $documents = array_map(static fn (array $row) => DocumentHydrator::document($class, $row), $rows);
            $this->load($class, $documents, $rows, $node);
            foreach ($rows as $i => $row) {
                yield [$row, $documents[$i]];
            }
        }
    }

    /** A key as an array can hold it: an int is not the text that has the same digits. */
    private static function name(mixed $key): string
    {
        return (string) Document::fromPHP([\is_float($key) && $key === floor($key) ? (int) $key : $key]);
    }
}
