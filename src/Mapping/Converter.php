<?php

declare(strict_types=1);

namespace Eyrie\Mapping;

/** PHP <-> database conversions. shortcut: hard-coded types, replace with registrable types when real needs show up. */
final class Converter
{
    public static function fromDb(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => is_bool($value) ? $value : in_array($value, ['t', '1', 1, 'true'], true),
            'string' => (string) $value,
            \DateTimeImmutable::class, \DateTimeInterface::class => new \DateTimeImmutable($value),
            default => is_subclass_of($type, \BackedEnum::class) ? $type::from($value) : $value,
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
}
