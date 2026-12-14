<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * PHP <-> database conversions. shortcut: hard-coded types, replace with registrable types when real needs show up.
 *
 * @internal
 */
final class Converter
{
    public static function fromDb(int|float|string|bool|null $value, string $type): mixed
    {
        if (null === $value) {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => \is_bool($value) ? $value : \in_array($value, ['t', '1', 1, 'true'], true),
            'string' => (string) $value,
            \DateTimeImmutable::class, \DateTimeInterface::class => new \DateTimeImmutable((string) $value),
            default => is_subclass_of($type, \BackedEnum::class) ? $type::from(\is_int($value) ? $value : (string) $value) : $value,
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
