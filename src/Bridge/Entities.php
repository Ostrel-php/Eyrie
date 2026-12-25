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
use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Metadata;
use Eyrie\Persister;
use Eyrie\Query;
use Eyrie\Schema\ColumnType;

/**
 * What the integrations of the frameworks share: entities found by values that come from a request.
 *
 * @phpstan-import-type Field from Metadata
 *
 * @internal
 */
final class Entities
{
    public static function isEntity(string $class): bool
    {
        return class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class);
    }

    /**
     * A value of a request as a value of a property, or as the primary key of a relation: null when it cannot be one, such as
     * "abc" for an int. The databases do not agree on such a value: MySQL finds every text equal to the number 0 of a JSON
     * body, and PostgreSQL throws.
     *
     * @param class-string $class
     *
     * @throws MappingException when the property is not stored in one column
     */
    public static function value(string $class, string $property, mixed $value): mixed
    {
        $field = self::field($class, $property) ?? throw new MappingException("{$class}::\${$property} is not a property stored in a column, nor a relation to an entity whose primary key has a single one");
        if (\is_object($value)) {
            return $value;
        }
        if (!\is_scalar($value) || (\is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')))) {
            return null;
        }
        $type = $field['type'];
        $scalar = match (true) {
            is_subclass_of($type, \BackedEnum::class) => (string) new \ReflectionEnum($type)->getBackingType(),
            default => Converter::valueType($type)->scalar ?? $type,
        };
        $value = match ($scalar) {
            'int' => self::int($value),
            'float' => is_numeric($value) && is_finite((float) $value) ? (float) $value : null,
            'bool' => match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => null,
            },
            'string' => \is_bool($value) ? null : (string) $value,
            default => \is_string($value) ? $value : null, // a date
        };
        if ('string' === $scalar && null !== $value && null !== $field['sqlType'] && 1 === preg_match('/^(numeric|decimal)/i', ColumnType::normalize($field['sqlType'])) && !is_numeric($value)) {
            return null;
        }
        if (null === $value || $scalar === $type) {
            return $value;
        }
        try {
            return Converter::fromDb($value, $type);
        } catch (\Exception|\ValueError|\TypeError) { // refused by the enum, the value object or the date
            return null;
        }
    }

    /** An integer in any of the forms that the validators of the frameworks accept: "12", "+12", "012" or " 12". */
    private static function int(int|float|string|bool $value): ?int
    {
        if (!\is_string($value)) {
            return \is_int($value) ? $value : null;
        }
        if (1 !== preg_match('/^\s*([+-]?)0*(\d+)\s*$/D', $value, $match)) {
            return null;
        }
        $digits = ('-' === $match[1] && '0' !== $match[2] ? '-' : '').$match[2];

        return (string) (int) $digits === $digits ? (int) $digits : null; // out of the range of an int
    }

    /**
     * The column of a property, or the one of the primary key that a relation refers to.
     *
     * @param class-string $class
     *
     * @return Field|null
     */
    public static function field(string $class, string $property): ?array
    {
        $meta = Metadata::for($class);
        if (isset($meta->fields[$property])) {
            return $meta->fields[$property];
        }
        $relation = $meta->relations[$property] ?? null;
        $key = null !== $relation && 'many-to-one' === $relation['kind'] ? array_values(Metadata::for($relation['target'])->keyFields()) : [];

        return 1 === \count($key) ? $key[0] : null;
    }

    /**
     * The entities that have these values. A value that the database refuses, such as a text for a uuid, matches nothing.
     *
     * @template T of object
     *
     * @param Query<T, T>          $query
     * @param array<string, mixed> $values by property, null for none
     *
     * @return list<T>
     */
    public static function find(Database $db, Query $query, array $values, int $limit = 1): array
    {
        foreach ($values as $property => $value) {
            $query = $query->wherePath($property, '=', $value);
        }
        $run = static fn (): array => $query->take($limit)->toList();
        try {
            return $db->pdo->inTransaction() ? $db->transaction($run) : $run(); // PostgreSQL cancels the transaction of an error
        } catch (\PDOException $e) {
            return str_starts_with((string) $e->getCode(), '22') ? [] : throw $e;
        }
    }

    /**
     * The entities whose values break a unique key: read as the key does, without the filters, and with the deleted rows
     * unless the key leaves them out.
     *
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $values by property
     * @param object|null          $entity the one that may keep its values, compared by primary key
     *
     * @return list<T>
     */
    public static function duplicates(Database $db, string $class, array $values, ?object $entity): array
    {
        $db = $db->withoutFilters();
        $meta = Metadata::for($class);
        $query = $db->from($class);
        if (null !== $meta->softDelete) {
            $ignored = array_filter([$meta->tenantColumn()]);
            $columns = array_diff(array_merge(...array_map(static fn (string $property) => array_values($meta->columns($property)), array_keys($values))), $ignored);
            foreach ($meta->uniqueKeys() as $key) {
                $unique = array_diff($key['columns'], $ignored);
                if (null === $key['where'] && [] === array_diff($unique, $columns) && [] === array_diff($columns, $unique)) {
                    $query = $query->withDeleted();
                }
            }
        }
        $found = self::find($db, $query, $values, 2);
        try {
            $key = null === $entity ? null : Persister::key($entity, $db->dialect);
        } catch (LogicException) {
            $key = null; // not inserted yet
        }

        return null === $key ? $found : array_values(array_filter($found, static fn (object $other) => Persister::key($other, $db->dialect) !== $key));
    }

    /**
     * The property of a primary key of one column, null for the others.
     *
     * @param class-string $class
     */
    public static function id(string $class): ?string
    {
        $keys = Metadata::for($class)->keys;

        return 1 === \count($keys) && null !== self::field($class, $keys[0]) ? $keys[0] : null;
    }

    /**
     * The users with these values, among all the tenants, with the relation that holds their tenant.
     *
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $values by property
     *
     * @return list<T>
     */
    public static function users(Database $db, string $class, array $values, int $limit = 1): array
    {
        return self::find($db, self::userQuery($db, $class), $values, $limit);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return Query<T, T>
     */
    public static function userQuery(Database $db, string $class): Query
    {
        $meta = Metadata::for($class);

        return null !== $meta->tenant && isset($meta->relations[$meta->tenant]) ? $db->from($class)->includePath($meta->tenant) : $db->from($class);
    }

    /**
     * Writes one column of the row of a user, and gives the value to the entity: neither the other changes of the entity nor
     * its version are written, so that a login does not depend on them.
     */
    public static function write(Database $db, object $user, string $property, #[\SensitiveParameter] string $value): void
    {
        $meta = Metadata::for($user::class);
        $field = $meta->fields[$property] ?? throw new LogicException("{$meta->class}::\${$property} is not a property stored in a column: it cannot hold a password nor a token");
        $where = implode(' AND ', array_map(static fn (string $column) => "\"$column\" = ?", array_values($meta->keyColumns())));
        $typed = 'string' === $field['type'] ? $value : Converter::fromDb($value, $field['type']);
        $db->execute(\sprintf('UPDATE "%s" SET "%s" = ? WHERE %s', $meta->table, $field['column'], $where), [$db->dialect->value($typed, $field['sqlType']), ...Persister::key($user, $db->dialect)]);
        if (!new \ReflectionProperty($user, $property)->isReadOnly()) {
            Hydrator::assign($user, $property, $typed);
        }
    }
}
