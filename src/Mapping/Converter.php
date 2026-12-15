<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Exception\MappingException;

/**
 * PHP <-> database conversions. shortcut: hard-coded types, replace with registrable types when real needs show up.
 *
 * @internal
 */
final class Converter
{
    /** A computed number: int or float, depending on its value. */
    public const string NUMBER = 'number';
    /** The result of mb_strpos(): an int, or false when the text is not found, which is null in SQL. */
    public const string POSITION = 'position';

    private static ?\DateTimeZone $zone = null;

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
            \DateTimeImmutable::class, \DateTimeInterface::class => new \DateTimeImmutable((string) $value)->setTimezone(self::zone()),
            'mixed' => $value,
            default => is_subclass_of($type, \BackedEnum::class)
                ? $type::from(\is_int($value) ? $value : (string) $value)
                : throw new MappingException("a column cannot be read into the type $type"),
        };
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

    public static function toDb(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s.uP'),
            default => $value,
        };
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
            default => throw new \InvalidArgumentException(\sprintf('A list can only hold scalars, enums and dates, %s given', get_debug_type($v))),
        }, $values)).'}';
    }
}
