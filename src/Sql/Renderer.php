<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Mapping\Converter;

/**
 * Renders compiled parts into SQL and positional parameters. Hot path: keep it minimal.
 *
 * @phpstan-import-type Part from SqlTranslator
 *
 * @internal
 */
final class Renderer
{
    /**
     * @param list<string|array<mixed>> $parts
     * @param list<mixed>               $slots  captured values
     * @param list<mixed>               $params
     */
    public static function render(array $parts, array $slots, string &$sql, array &$params): void
    {
        foreach ($parts as $part) {
            /** @var Part $part */
            if (\is_string($part)) {
                $sql .= $part;
                continue;
            }
            if ('truth' === $part[0]) {
                // a comparison with a null value is unknown in SQL: neither true nor false
                $condition = '';
                $values = [];
                self::render($part[1], $slots, $condition, $values);
                $sql .= match (true) {
                    \in_array(null, $values, true) => '('.$condition.($part[2] ? ' IS NOT TRUE)' : ' IS TRUE)'),
                    $part[2] => 'NOT ('.$condition.')',
                    default => $condition,
                };
                array_push($params, ...$values);
                continue;
            }
            $value = Converter::toDb($slots[$part[1]]);
            switch ($part[0]) {
                case 'p':
                    $sql .= '?';
                    $params[] = match ($part[2]) {
                        null => $value,
                        'prefix' => self::escapeLike($value).'%',
                        'suffix' => '%'.self::escapeLike($value),
                        'contains' => '%'.self::escapeLike($value).'%',
                    };
                    break;
                case 'eq':
                    [, , $left, $negated, $compensate] = $part;
                    $sql .= '(';
                    self::render($left, $slots, $sql, $params);
                    if (null === $value) {
                        $sql .= $negated ? ' IS NOT NULL)' : ' IS NULL)';
                        break;
                    }
                    $sql .= $negated ? ' <> ?' : ' = ?';
                    $params[] = $value;
                    if ($compensate) {
                        $sql .= ' OR ';
                        self::render($left, $slots, $sql, $params);
                        $sql .= ' IS NULL';
                    }
                    $sql .= ')';
                    break;
                case 'in':
                    // one array parameter: no limit on the size of the list, and the same SQL for every size
                    $values = array_map(Converter::toDb(...), (array) $slots[$part[1]]);
                    $list = array_filter($values, static fn (mixed $v) => null !== $v);
                    $sql .= '(';
                    self::render($part[2], $slots, $sql, $params);
                    $sql .= ' = ANY(?)';
                    $params[] = Converter::toArray($list);
                    if (\count($list) < \count($values)) {
                        $sql .= ' OR ';
                        self::render($part[2], $slots, $sql, $params);
                        $sql .= ' IS NULL';
                    }
                    $sql .= ')';
                    break;
            }
        }
    }

    private static function escapeLike(mixed $value): string
    {
        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new \InvalidArgumentException(\sprintf('A LIKE pattern must be a string, %s given', get_debug_type($value)));
        }

        // PostgreSQL: backslash is the default LIKE escape character
        return addcslashes((string) $value, '%_\\');
    }
}
