<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use Eyrie\Mapping\SqlFunction;

/** Functions and operators of PostgreSQL, for the closures. */
final class Text
{
    #[SqlFunction('initcap')]
    public static function capitalize(string $text): string
    {
        return mb_convert_case($text, \MB_CASE_TITLE);
    }

    #[SqlFunction('nullif')]
    public static function unless(string $text, string $value): ?string
    {
        return $text === $value ? null : $text;
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction('strpos')]
    public static function position(string $text, string $needle): int
    {
        return (int) mb_strpos($text, $needle) + (str_contains($text, $needle) ? 1 : 0);
    }

    /** @param array<string, mixed> $json */
    #[SqlFunction(expression: '{0} ->> {1}')]
    public static function json(array $json, string $key): ?string
    {
        $value = $json[$key] ?? null;

        return null === $value || \is_scalar($value) ? (string) $value : null;
    }

    /** A closure of the class itself. */
    public static function capitalized(): \Closure
    {
        return static fn (\App\User $u) => self::capitalize($u->lastName);
    }
}

#[SqlFunction('reverse')]
function reversed(string $text): string
{
    return strrev($text);
}
