<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

use Eyrie\Document\DocumentQuery;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Exception\LogicException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Converter;

/**
 * The part of Entities about the documents of MongoDB.
 *
 * @internal
 */
final class Documents
{
    /**
     * The type of a field that holds one value, the one of the key for a reference.
     *
     * @param class-string $class
     * @param string       $path  a property, or one of an embedded object: `address.city`
     */
    public static function field(string $class, string $path): ?string
    {
        $fields = DocumentMetadata::for($class)->fields;
        $type = null;
        foreach (explode('.', $path) as $property) {
            $type = ($fields[$property] ?? null)?->type;
            $fields = FieldType::OBJECT === $type?->kind ? DocumentMetadata::embedded($type->className()) : [];
        }
        $type = $type?->stored();

        return FieldType::VALUE === $type?->kind ? $type->class : null;
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $values by property
     *
     * @return list<T>
     */
    public static function duplicates(DocumentStore $store, string $class, array $values, ?object $document): array
    {
        $meta = DocumentMetadata::for($class);
        $query = $store->withoutFilters()->from($class);
        if (array_any($meta->indexes, static fn (array $index) => $index['unique'] && self::same($index['properties'], array_keys($values), $meta->tenant))) {
            $query = $query->withDeleted(); // the index holds them too
        }
        foreach ($values as $path => $value) {
            $query = $query->wherePath($path, '=', $value);
        }
        $key = null === $document || null === Hydrator::read($document, $meta->key->property) ? null : DocumentHydrator::key($document);

        return array_values(array_filter($query->take(2)->toList(), static fn (object $other) => null === $key || DocumentHydrator::key($other) != $key));
    }

    /**
     * Whether two lists have the same properties, apart from the tenant.
     *
     * @param array<string> $index
     * @param array<string> $properties
     */
    private static function same(array $index, array $properties, ?string $tenant): bool
    {
        $index = array_diff($index, [$tenant]);
        $properties = array_diff($properties, [$tenant]);

        return [] === array_diff($index, $properties) && [] === array_diff($properties, $index);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return DocumentQuery<T, T>
     */
    public static function userQuery(DocumentStore $store, string $class): DocumentQuery
    {
        $meta = DocumentMetadata::for($class);
        $query = $store->from($class);

        return null !== $meta->tenant && FieldType::REFERENCE === $meta->fields[$meta->tenant]->type->kind ? $query->includePath($meta->tenant) : $query;
    }

    /** @param class-string $class */
    public static function isWritable(string $class, string $property): bool
    {
        return FieldType::VALUE === (DocumentMetadata::for($class)->fields[$property] ?? null)?->type->kind;
    }

    /** Writes one field of a document, without its version. */
    public static function write(DocumentStore $store, object $document, string $property, #[\SensitiveParameter] string $value): mixed
    {
        $meta = DocumentMetadata::for($document::class);
        $field = $meta->fields[$property] ?? throw new LogicException(\sprintf('%s::$%s is not stored', $document::class, $property));
        $typed = 'string' === $field->type->class ? $value : Converter::fromDb($value, $field->type->class);
        $store->connection->update($meta->collection, [['q' => ['_id' => DocumentHydrator::key($document)], 'u' => ['$set' => [$field->stored => DocumentHydrator::write($typed, $field->type)]]]]);

        return $typed;
    }
}
