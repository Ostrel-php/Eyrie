<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\UntranslatableExpression;

/**
 * The patterns of `\DateTimeImmutable::format()` for the function TO_CHAR() of PostgreSQL.
 *
 * @internal
 */
final class DateFormat
{
    private const array LETTERS = [
        'd' => 'DD', 'D' => 'Dy', 'j' => 'FMDD', 'l' => 'FMDay', 'N' => 'ID', 'W' => 'IW', 'F' => 'FMMonth', 'm' => 'MM', 'M' => 'Mon',
        'n' => 'FMMM', 'o' => 'IYYY', 'Y' => 'YYYY', 'y' => 'YY', 'a' => 'am', 'A' => 'AM', 'g' => 'FMHH12', 'G' => 'FMHH24',
        'h' => 'HH12', 'H' => 'HH24', 'i' => 'MI', 's' => 'SS', 'u' => 'US', 'v' => 'MS',
    ];

    public static function toChar(string $format): string
    {
        $pattern = '';
        $coded = false;
        for ($i = 0, $length = \strlen($format); $i < $length; ++$i) {
            $letter = $format[$i];
            if (isset(self::LETTERS[$letter])) {
                // an empty text keeps two codes apart: YY and YYYY
                $pattern .= ($coded ? '""' : '').self::LETTERS[$letter];
                $coded = true;
                continue;
            }
            $escaped = '\\' === $letter && $i + 1 < $length;
            if (!$escaped && 1 === preg_match('/[a-z]/i', $letter)) {
                throw new UntranslatableExpression("The letter $letter of format('$format') has no equivalent in PostgreSQL");
            }
            $letter = $escaped ? $format[++$i] : $letter;
            $pattern .= str_contains('-/:., ', $letter) ? $letter : '"'.addcslashes($letter, '"\\').'"';
            $coded = false;
        }

        return $pattern;
    }
}
