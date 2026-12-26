<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Mapping\Converter;

/**
 * The PostgreSQL types: the one of a PHP type, and the names given by the catalog to the ones written by hand.
 *
 * @internal
 */
final class ColumnType
{
    private const array ALIASES = [
        'int' => 'integer', 'int4' => 'integer', 'int8' => 'bigint', 'int2' => 'smallint', 'bool' => 'boolean',
        'float' => 'double precision', 'float8' => 'double precision', 'float4' => 'real', 'decimal' => 'numeric',
        'varchar' => 'character varying', 'char' => 'character', 'timestamp' => 'timestamp without time zone',
        'timestamptz' => 'timestamp with time zone', 'time' => 'time without time zone', 'timetz' => 'time with time zone',
    ];

    /** Changes of type that keep every value. */
    private const array WIDENING = [
        'smallint' => ['integer', 'bigint', 'numeric'], 'integer' => ['bigint', 'numeric'], 'bigint' => ['numeric'],
        'real' => ['double precision'], 'character varying' => ['text'], 'character' => ['text'],
    ];

    /** @return array{string, list<string>}|null the type of a PHP type, and the other ones holding the same values */
    public static function of(string $phpType): ?array
    {
        if (is_subclass_of($phpType, \BackedEnum::class)) {
            $phpType = (string) new \ReflectionEnum($phpType)->getBackingType();
        } elseif (is_a($phpType, \DateTimeInterface::class, true)) {
            $phpType = \DateTimeInterface::class;
        } elseif (class_exists($phpType) || interface_exists($phpType)) {
            $phpType = Converter::valueType($phpType)->scalar ?? $phpType;
        }

        return match ($phpType) {
            'int' => ['bigint', ['integer', 'smallint']],
            'float' => ['double precision', ['real', 'numeric']],
            'bool' => ['boolean', []],
            'string' => ['text', ['character varying', 'character', 'citext', 'uuid', 'json', 'jsonb', 'xml', 'inet', 'numeric']],
            'array' => ['jsonb', ['json']],
            \DateTimeInterface::class => ['timestamp with time zone', ['timestamp without time zone', 'date']],
            default => null,
        };
    }

    /** `VARCHAR(50)` as the catalog writes it: `character varying(50)`. */
    public static function normalize(string $type): string
    {
        $type = trim((string) preg_replace(['/\s+/', '/\s*([(,])\s*/', '/\s+\)/'], [' ', '$1', ')'], $type));
        $type = (string) preg_replace_callback("/'(?:[^']|'')*'|[^']+/", static fn (array $m) => "'" === $m[0][0] ? $m[0] : strtolower($m[0]), $type); // not the values of an ENUM
        if (1 !== preg_match('/^([a-z0-9_" ]+?)(\([^)]*\))?( with(?:out)? time zone)?((?:\[\])*)$/', $type, $m)) {
            return $type;
        }
        $base = $m[1].$m[3];
        $base = self::ALIASES[$base] ?? $base;
        $size = $m[2];

        // the precision of a time is written before its time zone
        return (str_contains($base, ' with') ? preg_replace('/ with/', $size.' with', $base, 1) : $base.$size).$m[4];
    }

    public static function base(string $type): string
    {
        return trim((string) preg_replace('/\([^)]*\)/', '', $type));
    }

    /** Whether a column of the database can hold the values of an entity. */
    public static function accepts(Column $expected, string $actual): bool
    {
        return $expected->type === $actual || \in_array(self::base($actual), $expected->compatible, true);
    }

    public static function widens(string $from, string $to): bool
    {
        return \in_array($to, self::WIDENING[self::base($from)] ?? [], true);
    }
}
