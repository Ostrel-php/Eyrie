<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Metadata;
use Eyrie\Persister;

/**
 * What the integrations of the frameworks share: entities found by the values of their properties.
 *
 * @internal
 */
final class Entities
{
    public static function isEntity(?string $class): bool
    {
        return null !== $class && class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class);
    }

    /**
     * A value of a request as a value of a property: null when it cannot be one, such as "abc" for an int. MySQL would
     * otherwise find every text equal to the number 0 of a JSON body.
     *
     * @param class-string $class
     */
    public static function value(string $class, string $property, mixed $value): mixed
    {
        $type = Metadata::for($class)->fields[$property]['type'] ?? null;
        if (null === $type || null === $value || \is_object($value)) {
            return $value;
        }
        if (!\is_scalar($value)) {
            return null;
        }
        if ('int' === $type) {
            return (string) (int) $value === (string) $value ? (int) $value : null;
        }
        try {
            return Converter::fromDb($value, $type);
        } catch (\Exception|\ValueError|\TypeError) { // not a value of this type
            return null;
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $values by property
     *
     * @return list<T>
     */
    public static function find(Database $db, string $class, array $values, int $limit = 1): array
    {
        $query = $db->from($class);
        foreach ($values as $property => $value) {
            $query = $query->wherePath($property, '=', $value);
        }

        return $query->take($limit)->toList();
    }

    /**
     * The entities other than one of them, compared by primary key: an entity that is not inserted yet is none of them.
     *
     * @template T of object
     *
     * @param list<T> $entities
     *
     * @return list<T>
     */
    public static function others(array $entities, ?object $entity, Database $db): array
    {
        if (null === $entity) {
            return $entities;
        }
        try {
            $key = Persister::key($entity, $db->dialect);
        } catch (LogicException) {
            return $entities;
        }

        return array_values(array_filter($entities, static fn (object $other) => $other::class !== $entity::class || Persister::key($other, $db->dialect) !== $key));
    }

    /**
     * The property of a primary key of one column, null for the others.
     *
     * @param class-string $class
     */
    public static function id(string $class): ?string
    {
        $meta = Metadata::for($class);

        return 1 === \count($meta->keys) && isset($meta->fields[$meta->keys[0]]) ? $meta->keys[0] : null;
    }
}
