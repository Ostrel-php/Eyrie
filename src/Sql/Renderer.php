<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Expression\Duration;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Query;

/**
 * Renders compiled parts into SQL and positional parameters. Hot path: keep it minimal.
 *
 * @phpstan-import-type Part from SqlTranslator
 * @phpstan-import-type Source from SqlTranslator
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
            if ('choose' === $part[0]) {
                self::render($slots[$part[1]] ? $part[2] : $part[3], $slots, $sql, $params);
                continue;
            }
            if ('zone' === $part[0]) {
                $sql .= '?';
                $params[] = self::zone(null === $part[1] ? Converter::zone() : $slots[$part[1]]);
                continue;
            }
            if ('shift' === $part[0]) {
                self::shift($part[2], $slots[$part[1]], $slots, $sql, $params);
                continue;
            }
            if ('substring' === $part[0]) {
                self::substring($part[1], $part[2], $part[3], $slots, $sql, $params);
                continue;
            }
            if ('each' === $part[0]) {
                /** @var list<list<mixed>> $elements the values captured by the condition, for each element of the list */
                $elements = $slots[$part[1]];
                foreach ($elements as $i => $values) {
                    $sql .= 0 === $i ? '(' : ('any' === $part[2] ? ' OR ' : ' AND ');
                    self::render($part[3], $values, $sql, $params);
                }
                $sql .= [] === $elements ? ('any' === $part[2] ? 'FALSE' : 'TRUE') : ')';
                continue;
            }
            if ('part' === $part[0]) {
                $sql .= '?';
                $params[] = null === $slots[$part[1]] ? null : self::values($slots[$part[1]], $part[2])[$part[3]];
                continue;
            }
            if ('several' === $part[0]) {
                [, $slot, $columns, $null, $negated, $source] = $part;
                if (null === $slots[$slot]) {
                    $sql .= "($null IS ".($negated ? 'NOT NULL)' : 'NULL)');
                    continue;
                }
                $conditions = [];
                foreach (self::values($slots[$slot], $source) as $i => $value) {
                    ['sql' => $column, 'nullable' => $nullable] = $columns[$i];
                    $conditions[] = match (true) {
                        null === $value => "$column IS ".($negated ? 'NOT NULL' : 'NULL'),
                        $negated => "$column <> ?".($nullable ? " OR $column IS NULL" : ''),
                        default => "$column = ?",
                    };
                    if (null !== $value) {
                        $params[] = $value;
                    }
                }
                $sql .= '('.implode($negated ? ' OR ' : ' AND ', $conditions).')';
                continue;
            }
            if ('tuples' === $part[0]) {
                self::tuples($part[2], $part[3], $part[4], $part[5], $slots[$part[1]], $sql, $params);
                continue;
            }
            $value = match (true) {
                'in' === $part[0] => null, // a list: converted below, element by element
                'eq' === $part[0] && isset($part[5]) => null === $slots[$part[1]] ? null : Converter::key($slots[$part[1]], $part[5])[0],
                default => Converter::toDb($slots[$part[1]]),
            };
            switch ($part[0]) {
                case 'p':
                    $sql .= '?';
                    $params[] = match ($part[2]) {
                        null => $value,
                        'prefix' => self::escapeLike($value).'%',
                        'suffix' => '%'.self::escapeLike($value),
                        'contains' => '%'.self::escapeLike($value).'%',
                        'characters' => self::characters($value),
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
                    [, , $subject, $entity, $nullable] = $part;
                    if ($slots[$part[1]] instanceof Query) {
                        $subquery = $slots[$part[1]]->toSubquery($entity);
                        if (null !== $subquery) {
                            self::inSubquery($subquery, $subject, $nullable, $slots, $sql, $params);
                            break;
                        }
                        $slots[$part[1]] = $slots[$part[1]]->toList();
                    }
                    $values = array_map(null === $entity ? Converter::toDb(...) : static fn (mixed $v) => null === $v ? null : Converter::key($v, $entity)[0], (array) $slots[$part[1]]);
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

    /**
     * The values of several columns: the primary key of an entity, or the properties of a value object.
     *
     * @param Source $source
     *
     * @return non-empty-list<mixed>
     */
    private static function values(mixed $value, array $source): array
    {
        return 'entity' === $source[0] ? Converter::key($value, $source[1]) : Converter::values($value, Metadata::for($source[1]), $source[2]);
    }

    /**
     * `in_array($s->line, $lines, true)`, on the columns of a foreign key.
     *
     * @param list<string> $columns
     * @param list<string> $types
     * @param class-string $entity
     * @param string       $null    the column that is null without entity
     * @param list<mixed>  $params
     */
    private static function tuples(array $columns, array $types, string $entity, string $null, mixed $list, string &$sql, array &$params): void
    {
        if ($list instanceof Query) {
            $subquery = $list->toSubquery($entity);
            if (null !== $subquery) {
                $sql .= '(('.implode(', ', $columns).") IN ({$subquery[0]}))";
                array_push($params, ...$subquery[1]);

                return;
            }
            $list = $list->toList();
        }
        $keys = array_map(static fn (mixed $value) => null === $value ? null : Converter::key($value, $entity), array_values((array) $list));
        $found = array_values(array_filter($keys, \is_array(...)));
        $sql .= '('.SqlTranslator::tuples($columns, $types).(\count($found) < \count($keys) ? " OR $null IS NULL)" : ')');
        foreach (array_keys($columns) as $i) {
            $params[] = Converter::toArray(array_column($found, $i));
        }
    }

    /**
     * The elements that are null are set apart: they would make the condition unknown, and PHP finds a null among them.
     *
     * @param array{string, list<mixed>} $subquery
     * @param list<string|array<mixed>>  $subject
     * @param list<mixed>                $slots
     * @param list<mixed>                $params
     */
    private static function inSubquery(array $subquery, array $subject, bool $nullable, array $slots, string &$sql, array &$params): void
    {
        [$select, $values] = $subquery;
        $sql .= '(';
        self::render($subject, $slots, $sql, $params);
        $sql .= " IN (SELECT v FROM ($select) AS q (v) WHERE v IS NOT NULL)";
        array_push($params, ...$values);
        if ($nullable) {
            $sql .= ' OR (';
            self::render($subject, $slots, $sql, $params);
            $sql .= " IS NULL AND EXISTS (SELECT 1 FROM ($select) AS q (v) WHERE v IS NULL))";
            array_push($params, ...$values);
        }
        $sql .= ')';
    }

    /** The name of a time zone. PostgreSQL reads an offset such as +02:00 the other way round, as POSIX does. */
    private static function zone(mixed $zone): string
    {
        $name = $zone instanceof \DateTimeZone ? $zone->getName() : throw new \InvalidArgumentException(\sprintf('setTimezone() expects a DateTimeZone, %s given', get_debug_type($zone)));

        return 1 === preg_match('/^[+-]\d/', $name) ? strtr($name, '+-', '-+') : $name;
    }

    /**
     * Adds a duration to a local time, as modify(). The months are added to the start of the month, then the rest of the
     * date: January 31 plus one month is March 3 in PHP, and February 28 in PostgreSQL.
     *
     * @param list<string|array<mixed>> $local
     * @param list<mixed>               $slots
     * @param list<mixed>               $params
     */
    private static function shift(array $local, mixed $text, array $slots, string &$sql, array &$params): void
    {
        $duration = \is_string($text) ? Duration::parse($text) : null;
        if (null === $duration) {
            throw new \InvalidArgumentException(\sprintf("modify() only takes durations in a query, such as '+1 month' or '-2 days 6 hours', %s given", \is_string($text) ? "'$text'" : get_debug_type($text)));
        }
        $sql .= '(';
        if (0 !== $duration->months) {
            $sql .= "DATE_TRUNC('month', ";
            self::render($local, $slots, $sql, $params);
            $sql .= ') + CAST(? AS INTERVAL) + (';
            $params[] = $duration->months.' months';
            self::render($local, $slots, $sql, $params);
            $sql .= " - DATE_TRUNC('month', ";
            self::render($local, $slots, $sql, $params);
            $sql .= '))';
        } else {
            self::render($local, $slots, $sql, $params);
        }
        if (0 !== $duration->days || 0 !== $duration->seconds) {
            $sql .= ' + CAST(? AS INTERVAL)';
            $params[] = $duration->days.' days '.$duration->seconds.' seconds';
        }
        $sql .= ')';
    }

    /**
     * mb_substr(), where a negative start or length counts from the end.
     *
     * @param list<string|array<mixed>>             $subject
     * @param array{literal: ?int, slot: ?int}      $start
     * @param array{literal: ?int, slot: ?int}|null $length
     * @param list<mixed>                           $slots
     * @param list<mixed>                           $params
     */
    private static function substring(array $subject, array $start, ?array $length, array $slots, string &$sql, array &$params): void
    {
        $number = static function (?array $argument, int $number) use (&$params): string {
            if (null === ($argument['slot'] ?? null)) {
                return (string) $number;
            }
            $params[] = $number;

            return 'CAST(? AS INTEGER)';
        };
        $from = self::integer($start, $slots) ?? 0;
        $count = self::integer($length, $slots);
        $cut = null !== $count && (0 > $count || 0 > $from);
        $sql .= ($cut ? 'LEFT(' : '').(0 > $from ? 'RIGHT(' : 'SUBSTRING(');
        self::render($subject, $slots, $sql, $params);
        $sql .= 0 > $from ? ', '.$number($start, -$from) : ' FROM '.$number($start, $from + 1);
        $sql .= null === $count || $cut ? '' : ' FOR '.$number($length, $count);
        $sql .= ')'.($cut ? ', '.$number($length, $count).')' : '');
    }

    /**
     * @param array{literal: ?int, slot: ?int}|null $argument
     * @param list<mixed>                           $slots
     */
    private static function integer(?array $argument, array $slots): ?int
    {
        $value = null === $argument ? null : (null === $argument['slot'] ? $argument['literal'] : $slots[$argument['slot']]);

        return null === $value || \is_int($value) ? $value : throw new \InvalidArgumentException(\sprintf('mb_substr() expects an int, %s given', get_debug_type($value)));
    }

    /** The characters given to trim(), where `a..z` is a range. */
    private static function characters(mixed $list): string
    {
        return (string) preg_replace_callback('/(.)\.\.(.)/s', static fn (array $m) => \ord($m[1]) <= \ord($m[2]) ? implode('', array_map(chr(...), range(\ord($m[1]), \ord($m[2])))) : $m[0], \is_string($list) ? $list : '');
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
