<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Hydrator;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;

/**
 * Writes documents by key. Stateless: only the given documents are written.
 *
 * @internal
 */
final readonly class Writer
{
    /** @param \Closure(string): array{value: mixed, document: ?object} $tenant the one of a class, see DocumentStore */
    public function __construct(private Connection $connection, private \Closure $tenant)
    {
    }

    /** @param array<object> $documents */
    public function insert(array $documents): void
    {
        $given = $rows = [];
        foreach ($documents as $document) {
            $given[spl_object_id($document)] = $document;
        }
        // the keys first: the documents may refer to each other
        foreach ($given as $document) {
            $meta = DocumentMetadata::for($document::class);
            $this->checkTenant($document, $meta);
            self::identify($document, $meta);
            if (null !== $meta->version && null === Hydrator::read($document, $meta->version)) {
                Hydrator::assign($document, $meta->version, 1);
            }
        }
        foreach ($given as $document) {
            $meta = DocumentMetadata::for($document::class);
            $row = DocumentHydrator::complete($document, $meta->fields);
            $rows[$meta->collection][] = ['_id' => $row['_id']] + $row;
        }
        foreach ($rows as $collection => $batch) {
            $this->connection->insert($collection, $batch);
        }
    }

    /** Gives an ObjectId to a document without key. */
    private static function identify(object $document, DocumentMetadata $meta): void
    {
        if (null !== Hydrator::read($document, $meta->key->property)) {
            return;
        }
        if (!$meta->key->type->isObjectId()) {
            throw new LogicException("{$meta->class}::\${$meta->key->property} has no value: only a key of the type ObjectId is generated");
        }
        Hydrator::assign($document, $meta->key->property, new ObjectId());
    }

    /**
     * @param list<string>|null $changed the fields to write, all of them when null
     *
     * @return int number of updated documents
     */
    public function update(object $document, ?array $changed = null): int
    {
        $meta = DocumentMetadata::for($document::class);
        $this->checkTenant($document, $meta, assign: false);
        $filter = $this->identity($document, $meta);
        $row = DocumentHydrator::row($document, $meta->fields);
        unset($row['_id']);
        if (null !== $changed) {
            $row = array_intersect_key($row, array_flip($changed));
        }
        $version = null === $meta->version ? null : $meta->fields[$meta->version]->stored;
        if (null !== $version) {
            unset($row[$version]);
        }
        if ([] === $row) {
            return 0;
        }
        $next = null === $version ? null : self::version($document, $meta) + 1;
        if (null !== $version) {
            $row[$version] = $next;
        }
        $updated = $this->connection->update($meta->collection, [['q' => $filter, 'u' => self::changes($row)]])->getMatchedCount();
        if (0 === $updated && (null !== $version || $this->isTenanted($meta))) {
            throw self::stale($document);
        }
        if (null !== $meta->version) {
            Hydrator::assign($document, $meta->version, $next);
        }
        Hydrator::written($document);

        return $updated;
    }

    /**
     * The operators that write fields: a null removes its field.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function changes(array $row): array
    {
        $set = array_filter($row, static fn (mixed $value) => null !== $value);
        $unset = array_diff_key($row, $set);

        return array_filter(['$set' => $set, '$unset' => array_fill_keys(array_keys($unset), true)]);
    }

    /** @return int number of deleted documents */
    public function delete(object $document): int
    {
        $meta = DocumentMetadata::for($document::class);
        $deleted = $this->connection->delete($meta->collection, $this->identity($document, $meta), true);

        return 0 < $deleted || null === $meta->version && !$this->isTenanted($meta) ? $deleted : throw self::stale($document);
    }

    /**
     * The condition matching a document of the tenant, in the version that was loaded.
     *
     * @return array<string, mixed>
     */
    private function identity(object $document, DocumentMetadata $meta): array
    {
        $filter = ['_id' => ['$eq' => DocumentHydrator::key($document)]];
        if (null !== $meta->version) {
            $filter[$meta->fields[$meta->version]->stored] = ['$eq' => self::version($document, $meta)];
        }
        if (null !== $meta->tenant && $this->isTenanted($meta)) {
            $filter[$meta->fields[$meta->tenant]->stored] = ['$eq' => ($this->tenant)($meta->class)['value']];
        }

        return $filter;
    }

    /** Whether the writes of a class are limited to the documents of a tenant: it has a #[Tenant], and forTenant() was used. */
    private function isTenanted(DocumentMetadata $meta): bool
    {
        return null !== $meta->tenant && null !== ($this->tenant)($meta->class)['value'];
    }

    /**
     * Refuses a document of another tenant than the one of the store.
     *
     * @param bool $assign gives the tenant to a document that has none: on insert
     */
    private function checkTenant(object $document, DocumentMetadata $meta, bool $assign = true): void
    {
        if (null === $meta->tenant || !$this->isTenanted($meta)) {
            return;
        }
        ['value' => $value, 'document' => $tenant] = ($this->tenant)($meta->class);
        $type = $meta->fields[$meta->tenant]->type;
        if (!\array_key_exists($meta->tenant, Hydrator::values($document))) {
            if ($assign) { // otherwise, the condition of the write keeps it to the documents of the tenant
                Hydrator::assign($document, $meta->tenant, FieldType::REFERENCE === $type->kind ? $tenant ?? DocumentHydrator::reference($type->className(), DocumentHydrator::read($value, $type->stored())) : DocumentHydrator::read($value, $type));
            }

            return;
        }
        if (self::name([DocumentHydrator::value(Hydrator::read($document, $meta->tenant))]) !== self::name([$value])) {
            throw new LogicException(\sprintf('%s belongs to another tenant than the one of the store (%s)', $meta->class, \is_scalar($value) || $value instanceof \Stringable ? $value : get_debug_type($value)));
        }
    }

    private static function version(object $document, DocumentMetadata $meta): int
    {
        $version = null === $meta->version ? null : Hydrator::read($document, $meta->version);

        return \is_int($version) ? $version : throw new LogicException("{$meta->class} has no version: load or insert it first");
    }

    private static function stale(object $document): StaleEntityException
    {
        $key = DocumentHydrator::key($document);

        return new StaleEntityException($document, \is_scalar($key) || $key instanceof \Stringable ? (string) $key : get_debug_type($key));
    }

    /**
     * Inserts the documents of a class, or updates the ones that have the same unique key, then gives each one its key.
     *
     * @param non-empty-list<object>       $documents
     * @param list<non-empty-list<string>> $paths     the properties of the unique key
     * @param bool                         $update    false: a document that exists is left unchanged
     */
    public function upsert(array $documents, array $paths, bool $update): void
    {
        $meta = DocumentMetadata::for($documents[0]::class);
        if (null !== $meta->version) {
            throw new LogicException("{$meta->class} has a #[Version], which an upsert cannot check: use insert() and update()");
        }
        $key = self::uniqueKey($meta, $paths);
        if (null !== $meta->tenant && !isset($key[$meta->tenant])) {
            throw new LogicException("The key of an upsert of {$meta->class} must contain its #[Tenant], so that the document of another tenant is never updated");
        }
        if (!$update && null !== $meta->softDelete) {
            throw new LogicException("{$meta->class} has a #[SoftDelete]: insertMissing() would leave a deleted document that has the key, which no query returns. Use upsert(), which restores it");
        }
        $updates = $filters = [];
        foreach ($documents as $document) {
            if ($document::class !== $meta->class) {
                throw new InvalidArgumentException(\sprintf('Expected documents of %s, %s given', $meta->class, $document::class));
            }
            $this->checkTenant($document, $meta);
            if (null !== $meta->softDelete && !\array_key_exists($meta->softDelete, Hydrator::values($document))) {
                Hydrator::assign($document, $meta->softDelete, null); // written, to restore a deleted document
            }
            $row = DocumentHydrator::row($document, $meta->fields);
            $filter = [];
            foreach ($key as $property => $field) {
                $filter[$field] = ['$eq' => $row[$field] ?? throw new LogicException("{$meta->class}::\${$property} has no value: an upsert finds the document by it")];
            }
            $name = self::name($filter);
            if (isset($filters[$name])) {
                throw new InvalidArgumentException("Two documents of {$meta->class} have the same key: give each one once");
            }
            $filters[$name] = $filter;
            self::identify($document, $meta);
            $given = array_diff_key(DocumentHydrator::complete($document, $meta->fields), $filter);
            $set = $update ? array_diff_key($given, ['_id' => true]) : [];
            $updates[] = ['q' => $filter, 'u' => ($update ? self::changes(array_diff_key($row, $filter, ['_id' => true])) : []) + ['$setOnInsert' => (object) array_diff_key($given, $set)], 'upsert' => true];
        }
        $inserted = $this->connection->update($meta->collection, $updates)->getUpsertedIds();
        if (!isset($key[$meta->key->property])) {
            $this->identifyAll($documents, $meta, $key, array_diff_key(array_values($filters), $inserted));
        }
        array_map(Hydrator::written(...), $documents);
    }

    /**
     * Gives to each document the key of the one that existed.
     *
     * @param non-empty-list<object>                                   $documents
     * @param array<string, string>                                    $key
     * @param array<int, non-empty-array<string, array{'$eq': mixed}>> $filters   by position of the document
     */
    private function identifyAll(array $documents, DocumentMetadata $meta, array $key, array $filters): void
    {
        $positions = array_flip(array_map(self::name(...), $filters));
        foreach (array_chunk($filters, 1000) as $chunk) {
            $match = 1 === \count($key) ? [current($key) => ['$in' => array_map(static fn (array $filter) => array_first($filter)['$eq'], $chunk)]] : ['$or' => $chunk];
            /** @var array<string, mixed> $found see Connection::TYPES */
            foreach ($this->connection->aggregate($meta->collection, [['$match' => $match], ['$project' => array_fill_keys(['_id', ...array_values($key)], 1)]]) as $found) {
                $filter = [];
                foreach ($key as $property => $field) {
                    $type = $meta->fields[$property]->type->stored();
                    $filter[$field] = ['$eq' => DocumentHydrator::write(DocumentHydrator::read($found[$field] ?? null, $type), $type)];
                }
                $position = $positions[self::name($filter)] ?? null;
                if (null !== $position) {
                    Hydrator::assign($documents[$position], $meta->key->property, DocumentHydrator::read($found['_id'], $meta->key->type));
                }
            }
        }
    }

    /** @param array<mixed> $filter */
    private static function name(array $filter): string
    {
        return (string) Document::fromPHP($filter);
    }

    /**
     * The key of the documents or a #[Unique], made of the given properties.
     *
     * @param list<non-empty-list<string>> $paths
     *
     * @return non-empty-array<string, string> the fields by property
     */
    private static function uniqueKey(DocumentMetadata $meta, array $paths): array
    {
        $properties = [];
        foreach ($paths as $path) {
            $properties[] = 1 === \count($path) ? $path[0] : throw new LogicException('The key of an upsert is made of properties of the document, such as fn(Product $p) => $p->sku');
        }
        sort($properties);
        foreach ([['properties' => [$meta->key->property], 'fields' => ['_id'], 'optional' => [], 'unique' => true], ...$meta->indexes] as $index) {
            $sorted = $index['properties'];
            sort($sorted);
            if ($index['unique'] && $sorted === $properties) {
                return array_combine($index['properties'], $index['fields']);
            }
        }
        throw new LogicException(\sprintf('$%s is neither the key nor a #[Unique] of %s: two insertions at the same time would both succeed', implode(', $', $properties), $meta->class));
    }
}
