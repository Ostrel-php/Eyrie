<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

use Eyrie\Database;
use Eyrie\Document\DocumentQuery;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Metadata;
use Eyrie\Persister;
use Eyrie\Query;
use Eyrie\Schema\ColumnType;
use MongoDB\BSON\ObjectId;

/**
 * What the integrations of the frameworks share: entities, or documents, found by values that come from a request.
 *
 * @internal
 */
final class Entities
{
    /** The columns whose values MySQL compares with a text as numbers: "abc" is 0. */
    private const string NUMBERS = '/^(numeric|decimal|smallint|integer|bigint|real|double|float|tinyint|mediumint|int)\b/';

    /** Whether a class is an entity or a document. */
    public static function isEntity(string $class): bool
    {
        return class_exists($class) && ([] !== new \ReflectionClass($class)->getAttributes(Entity::class) || DocumentMetadata::isDocument($class));
    }

    /**
     * A value of a request as a value of a property, or as the primary key of a relation: null when it cannot be one, such as
     * "abc" for an int. The databases do not agree on such a value: MySQL finds every text equal to the number 0 of a JSON
     * body, and PostgreSQL throws.
     *
     * @param class-string $class
     * @param bool         $exact whether an integer has a single form: the identifier of a user, whose failed logins are counted
     *
     * @throws MappingException when the property is not stored in one column
     */
    public static function value(string $class, string $property, mixed $value, bool $exact = false): mixed
    {
        $field = self::field($class, $property) ?? throw new MappingException("{$class}::\${$property} is not a property stored in a column, nor a relation to an entity whose primary key has a single one");
        $type = $field['type'];
        if (\is_object($value)) {
            if ($value instanceof $type || $value instanceof \DateTimeInterface || !$value instanceof \Stringable || self::isEntity($value::class)) {
                return $value;
            }
            $value = (string) $value; // such as the text given by $request->string() in Laravel
        }
        if (!\is_scalar($value) || (\is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')))) {
            return null;
        }
        if (ObjectId::class === $type) {
            return \is_string($value) && 1 === preg_match('/^[0-9a-f]{24}$/iD', $value) ? new ObjectId($value) : null;
        }
        if (is_a($type, \DateTimeInterface::class, true)) {
            return \is_string($value) ? self::date($value, $type) : null;
        }
        $scalar = match (true) {
            is_subclass_of($type, \BackedEnum::class) => (string) new \ReflectionEnum($type)->getBackingType(),
            default => Converter::valueType($type)->scalar ?? $type,
        };
        $value = match ($scalar) {
            'int' => self::int($value, $exact),
            'float' => is_numeric($value) && is_finite((float) $value) ? (float) $value : null,
            'bool' => match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => null,
            },
            'string' => \is_bool($value) ? null : (string) $value,
            default => $value,
        };
        if ('string' === $scalar && null !== $field['sqlType'] && 1 === preg_match(self::NUMBERS, ColumnType::normalize($field['sqlType'])) && !is_numeric($value)) {
            return null;
        }
        if (null === $value || $scalar === $type) {
            return $value;
        }
        try {
            return Converter::fromDb($value, $type);
        } catch (\Exception|\ValueError|\TypeError) { // refused by the enum or the value object
            return null;
        }
    }

    /** An integer in any of the forms that the validators of the frameworks accept: "12", "+12", "012", " 12" or the JSON number 12.0. */
    private static function int(int|float|string|bool $value, bool $exact): ?int
    {
        if (\is_float($value)) {
            return floor($value) === $value && abs($value) < 2 ** 53 ? (int) $value : null;
        }
        if (!\is_string($value)) {
            return \is_int($value) ? $value : null;
        }
        if (1 !== preg_match('/^\s*([+-]?)0*(\d+)\s*$/D', $value, $match)) {
            return null;
        }
        $digits = ('-' === $match[1] && '0' !== $match[2] ? '-' : '').$match[2];
        if ($exact && $digits !== $value) {
            return null;
        }

        return (string) (int) $digits === $digits ? (int) $digits : null; // out of the range of an int
    }

    /** An ISO 8601 date, in the time zone of PHP unless it has its own. PHP would read "tomorrow", and February 31 as March 3. */
    private static function date(string $value, string $type): ?\DateTimeInterface
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/D', $value)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, Converter::zone());
        } catch (\Exception) {
            return null;
        }
        if (false !== \DateTimeImmutable::getLastErrors()) {
            return null;
        }
        $date = $date->setTimezone(Converter::zone());

        return is_a($type, \DateTime::class, true) || is_subclass_of($type, \DateTimeImmutable::class) ? $type::createFromInterface($date) : $date;
    }

    /**
     * The type of a property stored as one value, or the one of the key that a relation refers to.
     *
     * @param class-string $class an entity or a document
     *
     * @return array{type: string, sqlType: ?string}|null
     */
    public static function field(string $class, string $property): ?array
    {
        if (DocumentMetadata::isDocument($class)) {
            $type = Documents::field($class, $property);

            return null === $type ? null : ['type' => $type, 'sqlType' => null];
        }
        $meta = Metadata::for($class);
        if (isset($meta->fields[$property])) {
            return ['type' => $meta->fields[$property]['type'], 'sqlType' => $meta->fields[$property]['sqlType']];
        }
        $relation = $meta->relations[$property] ?? null;
        $key = null !== $relation && 'many-to-one' === $relation['kind'] ? array_values(Metadata::for($relation['target'])->keyFields()) : [];

        return 1 === \count($key) ? ['type' => $key[0]['type'], 'sqlType' => $key[0]['sqlType']] : null;
    }

    /**
     * The entities that have these values. A value that the database refuses, such as a text for a uuid, matches nothing.
     *
     * @template T of object
     *
     * @param Query<T, T>|DocumentQuery<T, T> $query
     * @param array<string, mixed>            $values by property, null for none
     *
     * @return list<T>
     */
    public static function find(Database|DocumentStore $db, Query|DocumentQuery $query, array $values, int $limit = 1): array
    {
        foreach ($values as $property => $value) {
            $query = $query->wherePath($property, '=', $value);
        }
        $run = static fn (): array => $query->take($limit)->toList();
        if ($db instanceof DocumentStore) {
            return $run();
        }
        try {
            return $db->pdo->inTransaction() ? $db->transaction($run) : $run(); // PostgreSQL cancels the transaction of an error
        } catch (\PDOException $e) {
            // 1525: a text that MySQL cannot read as a date
            return str_starts_with((string) $e->getCode(), '22') || 1525 === ($e->errorInfo[1] ?? null) ? [] : throw $e;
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
    public static function duplicates(Database|DocumentStore $db, string $class, array $values, ?object $entity): array
    {
        if ($db instanceof DocumentStore) {
            return Documents::duplicates($db, $class, $values, $entity);
        }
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
     * The properties of the primary key.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    public static function keys(string $class): array
    {
        return DocumentMetadata::isDocument($class) ? [DocumentMetadata::for($class)->key->property] : Metadata::for($class)->keys;
    }

    /**
     * The property of a primary key of one column, null for the others.
     *
     * @param class-string $class
     */
    public static function id(string $class): ?string
    {
        $keys = self::keys($class);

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
    public static function users(Database|DocumentStore $db, string $class, array $values, int $limit = 1): array
    {
        return self::find($db, self::userQuery($db, $class), $values, $limit);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return Query<T, T>|DocumentQuery<T, T>
     */
    public static function userQuery(Database|DocumentStore $db, string $class): Query|DocumentQuery
    {
        if ($db instanceof DocumentStore) {
            return Documents::userQuery($db, $class);
        }
        $meta = Metadata::for($class);

        return null !== $meta->tenant && isset($meta->relations[$meta->tenant]) ? $db->from($class)->includePath($meta->tenant) : $db->from($class);
    }

    /** Whether write() can write a property: one in a column, outside of a value object. */
    public static function isWritable(string $class, string $property): bool
    {
        if (DocumentMetadata::isDocument($class)) {
            return class_exists($class) && Documents::isWritable($class, $property);
        }

        return class_exists($class) && isset(Metadata::for($class)->fields[$property]) && !str_contains($property, '.');
    }

    /**
     * Writes one column of the row of a user, and gives the value to the entity: neither the other changes of the entity nor
     * its version are written, so that a login does not depend on them. A readonly property keeps its value, in the database
     * too: the session of the user holds the previous one, and would be refused.
     */
    public static function write(Database|DocumentStore $db, object $user, string $property, #[\SensitiveParameter] string $value): void
    {
        if (!self::isWritable($user::class, $property)) {
            throw new LogicException(\sprintf('%s::$%s is not a property stored in a column: it cannot hold a password nor a token', $user::class, $property));
        }
        if (new \ReflectionProperty($user, $property)->isReadOnly()) {
            return;
        }
        if ($db instanceof DocumentStore) {
            Hydrator::assign($user, $property, Documents::write($db, $user, $property, $value));

            return;
        }
        $meta = Metadata::for($user::class);
        $field = $meta->fields[$property];
        $where = implode(' AND ', array_map(static fn (string $column) => "\"$column\" = ?", array_values($meta->keyColumns())));
        $typed = 'string' === $field['type'] ? $value : Converter::fromDb($value, $field['type']);
        $db->execute(\sprintf('UPDATE "%s" SET "%s" = ? WHERE %s', $meta->table, $field['column'], $where), [$db->dialect->value($typed, $field['sqlType']), ...Persister::key($user, $db->dialect)]);
        Hydrator::assign($user, $property, $typed);
    }
}
