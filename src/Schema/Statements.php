<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/**
 * Separates the statements of a file as the `mysql` client does: at each semicolon, except in a text, a name, a comment,
 * or between two DELIMITER lines, around the body of a function.
 *
 * @internal
 */
final class Statements
{
    /** @return list<string> without the comments that are alone */
    public static function split(string $sql): array
    {
        $statements = [];
        $delimiter = ';';
        $current = '';
        $length = \strlen($sql);
        for ($i = 0; $i < $length;) {
            if ('' === $current) {
                $i += strspn($sql, " \t\r\n", $i);
                if (1 === preg_match('/\GDELIMITER[ \t]+(\S+)[ \t]*(?:\r?\n|$)/i', $sql, $m, 0, $i)) {
                    $delimiter = $m[1];
                    $i += \strlen($m[0]);
                    continue;
                }
            }
            // MySQL runs what is written in /*! */
            if (1 === preg_match('/\G(?:--(?=\s|$)[^\n]*+|#[^\n]*+|\/\*(?!!).*?\*\/)/s', $sql, $m, 0, $i)) {
                $current .= '' === $current ? '' : $m[0];
                $i += \strlen($m[0]);
            } elseif (1 === preg_match('/\G(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*+`)/s', $sql, $m, 0, $i)) {
                $current .= $m[0];
                $i += \strlen($m[0]);
            } elseif (0 === substr_compare($sql, $delimiter, $i, \strlen($delimiter))) {
                $statements[] = $current;
                $current = '';
                $i += \strlen($delimiter);
            } elseif ($i < $length) {
                $text = substr($sql, $i, max(1, strcspn($sql, "'\"`#/-".$delimiter[0], $i)));
                $current .= $text;
                $i += \strlen($text);
            }
        }

        return array_values(array_filter(array_map(trim(...), [...$statements, $current]), static fn (string $statement) => '' !== $statement));
    }
}
