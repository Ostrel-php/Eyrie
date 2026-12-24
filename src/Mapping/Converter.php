<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use Eyrie\Persister;
use Eyrie\Sql\Dialect;
use Eyrie\Sql\SqlTranslator;

/**
 * PHP <-> database conversions, by the type of the property and by the class of the value.
 *
 * @internal
 */
final class Converter
{
    /** A computed number: int or float, depending on its value. */
    public const string NUMBER = 'number';
    /** The result of mb_strpos(): an int, or false when the text is not found, which is null in SQL. */
    public const string POSITION = 'position';

    /** Start of the type of a date that the database gives in UTC, without saying it. */
    public const string UTC = 'utc:';

    private static ?\DateTimeZone $zone = null;
    /** @var array<string, ValueType> by class, bounded by the number of classes: safe in worker mode */
    private static array $values = [];

    public static function fromDb(int|float|string|bool|null $value, string $type): mixed
    {
        if (null === $value) {
            return self::POSITION === $type ? false : null;
        }

        return match ($type) {
            'int', self::POSITION => (int) $value,
            'float' => (float) $value,
            'bool' => \is_bool($value) ? $value : \in_array($value, ['t', '1', 1, 'true'], true),
            'string' => (string) $value,
            self::NUMBER => self::number($value),
            \DateTimeImmutable::class, \DateTimeInterface::class => self::date((string) $value),
            'array' => self::json((string) $value),
            'mixed' => $value,
            default => match (true) {
                'u' === $type[0] && str_starts_with($type, self::UTC) => self::fromDb($value.'+00:00', self::phpType($type)),
                is_subclass_of($type, \BackedEnum::class) => $type::from(\is_int($value) ? $value : (string) $value),
                is_a($type, \DateTime::class, true), is_a($type, \DateTimeImmutable::class, true) => $type::createFromInterface(self::date((string) $value)),
                default => (self::valueType($type) ?? throw new MappingException("a column cannot be read into the type $type"))->read($value),
            },
        };
    }

    /** The type of the property, for one that Dialect::type() gives. */
    public static function phpType(string $type): string
    {
        return str_starts_with($type, self::UTC) ? substr($type, \strlen(self::UTC)) : $type;
    }

    private static function date(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value)->setTimezone(self::zone());
    }

    /** @return array<mixed>|null */
    private static function json(string $value): ?array
    {
        try {
            $array = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MappingException("the column does not hold JSON: {$e->getMessage()}", previous: $e);
        }

        return null === $array || \is_array($array) ? $array : throw new MappingException('the column holds a JSON value that is not an array');
    }

    /**
     * Whether a property of this type can be stored. Keeps its conversion, for the values that the queries capture.
     *
     * @param ValueObject|null $definition given by the property, instead of the class
     */
    public static function supports(string $type, ?ValueObject $definition = null): bool
    {
        if (null !== $definition) {
            $value = ValueType::of($type, $definition) ?? throw new MappingException("#[ValueObject] is for a property typed with a class, not $type");
            if (isset(self::$values[$type]) && self::$values[$type]->definition != $definition) {
                throw new MappingException("$type has two different #[ValueObject]: a class is always stored in the same way");
            }
            self::$values[$type] = $value;

            return true;
        }

        return \in_array($type, ['int', 'float', 'bool', 'string', 'array', 'mixed', \DateTimeInterface::class], true)
            || is_subclass_of($type, \BackedEnum::class)
            || is_a($type, \DateTime::class, true)
            || is_a($type, \DateTimeImmutable::class, true)
            || null !== self::valueType($type);
    }

    /** The conversion of a value object, by its class or one that it extends. */
    public static function valueType(string $class): ?ValueType
    {
        if (isset(self::$values[$class])) {
            return self::$values[$class];
        }
        foreach (self::$values as $known => $type) {
            if (null !== $type->definition && is_a($class, $known, true)) {
                return $type; // a UuidV7 in a property typed with Uuid
            }
        }
        $type = ValueType::of($class);
        if (null !== $type) {
            /* @var class-string $class as ValueType found it */
            self::$values[$class] = $type;
        }

        return $type;
    }

    /** The time zone of PHP, the one of the dates in queries too: the one of the database session does not matter. */
    public static function zone(): \DateTimeZone
    {
        $name = date_default_timezone_get();

        return null !== self::$zone && self::$zone->getName() === $name ? self::$zone : self::$zone = new \DateTimeZone($name);
    }

    /** PostgreSQL returns NUMERIC values, such as averages, as strings. */
    public static function number(int|float|string|bool|null $value): int|float|null
    {
        return match (true) {
            \is_int($value), \is_float($value) => $value,
            \is_string($value) && is_numeric($value) => str_contains($value, '.') || str_contains(strtolower($value), 'e') ? (float) $value : (int) $value,
            default => null,
        };
    }

    /** A value as PostgreSQL reads it. */
    public static function toDb(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s.uP'),
            \is_array($value) => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            \is_object($value) && null !== $type = self::valueType($value::class) => self::toDb(($type->to)($value)),
            default => $value,
        };
    }

    /** What changes how a value compared with a column is sent: its type without time zone, or whether it holds texts or numbers. */
    public static function hint(?string $phpType, ?string $sqlType): ?string
    {
        return SqlTranslator::zoneless($sqlType) ?? match ($phpType) {
            'string' => 'text',
            'int', 'float' => 'number',
            default => null,
        };
    }

    /**
     * The primary key of an entity compared with a relation, or given to one. A key of one column is accepted as is.
     *
     * @param class-string $entity
     *
     * @return non-empty-list<mixed> in the order of its columns
     */
    public static function key(mixed $value, string $entity, Dialect $dialect): array
    {
        return match (true) {
            $value instanceof $entity => Persister::key($value, $dialect),
            \is_object($value) && [] !== new \ReflectionClass($value)->getAttributes(Entity::class) => throw new InvalidArgumentException(\sprintf('A %s is compared with a %s', $entity, $value::class)),
            1 === \count($fields = array_values(Metadata::for($entity)->keyFields())) => [$dialect->value($value, self::hint($fields[0]['type'], $fields[0]['sqlType']))],
            default => throw new InvalidArgumentException(\sprintf('The primary key of %s has several columns: give an entity, or a reference(), instead of %s', $entity, get_debug_type($value))),
        };
    }

    /**
     * The values of a value object of several columns, in the order of its columns, all null without object.
     *
     * @param string $path the one of the property that holds it
     *
     * @return non-empty-list<mixed>
     */
    public static function values(mixed $value, Metadata $meta, string $path, Dialect $dialect): array
    {
        $class = $meta->objects[$path]['class'];
        if (null !== $value && !$value instanceof $class) {
            throw new InvalidArgumentException(\sprintf('%s::$%s is a %s, %s given', $meta->class, $path, $class, get_debug_type($value)));
        }
        $properties = null === $value ? [] : Hydrator::values($value);
        $values = [];
        foreach ($meta->objects[$path]['properties'] as $property) {
            $child = $path.'.'.$property;
            isset($meta->objects[$child])
                ? array_push($values, ...self::values($properties[$property] ?? null, $meta, $child, $dialect))
                : $values[] = $dialect->value($properties[$property] ?? null, $meta->fields[$child]['sqlType']);
        }

        return $values;
    }

    /**
     * A PostgreSQL array, sent as a single parameter: `{1,2}`, `{"active","pending"}`.
     *
     * @param array<mixed> $values values without null, already converted by toDb()
     */
    public static function toArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (mixed $v): string => match (true) {
            \is_int($v) => (string) $v,
            \is_float($v) => var_export($v, true), // a cast to string would lose digits
            \is_bool($v) => $v ? 't' : 'f',
            \is_string($v), $v instanceof \Stringable => '"'.addcslashes((string) $v, '"\\').'"',
            default => throw new InvalidArgumentException(\sprintf('A list can only hold scalars, enums and dates, %s given', get_debug_type($v))),
        }, $values)).'}';
    }
}
