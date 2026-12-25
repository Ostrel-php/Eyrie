<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Expression\Duration;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Query;

/**
 * Renders compiled parts into SQL and positional parameters. Hot path: keep it minimal.
 *
 * @phpstan-import-type Part from SqlTranslator
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type Source from SqlTranslator
 *
 * @internal
 */
final readonly class Renderer
{
    /**
     * @param \Closure(class-string): (int|string|null)                             $tenant  the tenant of an entity with a #[Tenant], null for all of them
     * @param \Closure(class-string, string): list<array{0: Parts, 1: list<mixed>}> $filters the conditions of the filters of an entity, in an alias, with their captured values
     */
    public function __construct(private Dialect $dialect, private ?\Closure $tenant = null, private ?\Closure $filters = null)
    {
    }

    /**
     * @param list<string|array<mixed>> $parts
     * @param list<mixed>               $slots  captured values
     * @param list<mixed>               $params
     */
    public function render(array $parts, array $slots, string &$sql, array &$params): void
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
                $this->render($part[1], $slots, $condition, $values);
                $sql .= match (true) {
                    \in_array(null, $values, true) => '('.$condition.($part[2] ? ' IS NOT TRUE)' : ' IS TRUE)'),
                    $part[2] => 'NOT ('.$condition.')',
                    default => $condition,
                };
                array_push($params, ...$values);
                continue;
            }
            if ('tenant' === $part[0]) {
                $value = null === $this->tenant ? throw new LogicException('This renderer has no tenant') : ($this->tenant)($part[2]);
                if (null === $value) {
                    $sql .= '1 = 1';
                } else {
                    $sql .= $part[1].' = ?';
                    $params[] = $value;
                }
                continue;
            }
            if ('filter' === $part[0]) {
                $conditions = null === $this->filters ? [] : ($this->filters)($part[2], $part[1]);
                foreach ($conditions as $i => [$condition, $values]) {
                    // a join of a relation that cannot be null: its row exists, unless the one it is joined from is missing
                    $sql .= 0 === $i ? $part[3].(null === $part[4] ? '' : '('.$part[4].' OR ') : ' AND ';
                    $this->render($condition, $values, $sql, $params);
                }
                $sql .= [] !== $conditions && null !== $part[4] ? ')' : '';
                continue;
            }
            if ('where' === $part[0]) {
                $where = '';
                $this->render($part[1], $slots, $where, $params);
                $sql .= '' === $where ? '' : ' WHERE '.substr($where, \strlen(' AND '));
                continue;
            }
            if ('filtered' === $part[0]) {
                $this->render(null !== $this->filters && [] !== ($this->filters)($part[2], $part[1]) ? $part[3] : $part[4], $slots, $sql, $params);
                continue;
            }
            if ('choose' === $part[0]) {
                $this->render($slots[$part[1]] ? $part[2] : $part[3], $slots, $sql, $params);
                continue;
            }
            if ('zone' === $part[0]) {
                $sql .= '?';
                $zone = null === $part[1] ? Converter::zone() : $slots[$part[1]];
                $params[] = $zone instanceof \DateTimeZone ? $this->dialect->zone($zone) : throw new InvalidArgumentException(\sprintf('setTimezone() expects a DateTimeZone, %s given', get_debug_type($zone)));
                continue;
            }
            if ('shift' === $part[0]) {
                $this->shift($part[2], $slots[$part[1]], $slots, $sql, $params);
                continue;
            }
            if ('substring' === $part[0]) {
                $this->substring($part[1], $part[2], $part[3], $slots, $sql, $params);
                continue;
            }
            if ('each' === $part[0]) {
                /** @var list<list<mixed>> $elements the values captured by the condition, for each element of the list */
                $elements = $slots[$part[1]];
                foreach ($elements as $i => $values) {
                    $sql .= 0 === $i ? '(' : ('any' === $part[2] ? ' OR ' : ' AND ');
                    $this->render($part[3], $values, $sql, $params);
                }
                $sql .= [] === $elements ? ('any' === $part[2] ? 'FALSE' : 'TRUE') : ')';
                continue;
            }
            if ('part' === $part[0]) {
                $sql .= '?';
                $params[] = null === $slots[$part[1]] ? null : $this->values($slots[$part[1]], $part[2])[$part[3]];
                continue;
            }
            if ('several' === $part[0]) {
                [, $slot, $columns, $null, $negated, $source] = $part;
                if (null === $slots[$slot]) {
                    $sql .= "($null IS ".($negated ? 'NOT NULL)' : 'NULL)');
                    continue;
                }
                $conditions = [];
                foreach ($this->values($slots[$slot], $source) as $i => $value) {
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
                $this->tuples($part[2], $part[3], $part[4], $part[5], $slots[$part[1]], $sql, $params);
                continue;
            }
            $value = match (true) {
                'in' === $part[0] => null, // a list: converted below, element by element
                'eq' === $part[0] && null !== $part[5] => null === $slots[$part[1]] ? null : Converter::key($slots[$part[1]], $part[5], $this->dialect)[0],
                default => $this->dialect->value($slots[$part[1]], 'eq' === $part[0] ? $part[6] : $part[3] ?? null),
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
                        'text' => self::text($value),
                        'concat' => \is_float($value) ? (string) $value : $value, // as PHP writes it
                        'duration' => self::duration($value)->text,
                        'months' => self::duration($value)->months,
                        'days' => self::duration($value)->days,
                        'seconds' => self::duration($value)->seconds,
                        'trim', 'ltrim', 'rtrim' => MysqlTranslator::pattern($part[2], self::characters($value)),
                    };
                    break;
                case 'eq':
                    [, , $left, $negated, $compensate] = $part;
                    $sql .= '(';
                    $start = \strlen($sql);
                    $this->render($left, $slots, $sql, $params);
                    if (null === $value) {
                        $sql .= $negated ? ' IS NOT NULL)' : ' IS NULL)';
                        break;
                    }
                    $sql = \is_array($slots[$part[1]]) ? substr($sql, 0, $start).$this->dialect->json(substr($sql, $start), $negated) : $sql.($negated ? ' <> ?' : ' = ?');
                    $params[] = $value;
                    if ($compensate) {
                        $sql .= ' OR ';
                        $this->render($left, $slots, $sql, $params);
                        $sql .= ' IS NULL';
                    }
                    $sql .= ')';
                    break;
                case 'in':
                    // one array parameter: no limit on the size of the list, and the same SQL for every size
                    [, , $subject, $entity, $nullable, $sqlType] = $part;
                    if ($slots[$part[1]] instanceof Query) {
                        $subquery = $slots[$part[1]]->toSubquery($entity);
                        if (null !== $subquery) {
                            $this->inSubquery($subquery, $subject, $nullable, $slots, $sql, $params);
                            break;
                        }
                        $slots[$part[1]] = $slots[$part[1]]->toList();
                    }
                    $values = array_map(null === $entity ? fn (mixed $v) => $this->dialect->value($v, $sqlType) : fn (mixed $v) => null === $v ? null : Converter::key($v, $entity, $this->dialect)[0], (array) $slots[$part[1]]);
                    $list = array_filter($values, static fn (mixed $v) => null !== $v);
                    $sql .= '(';
                    $this->render($part[2], $slots, $sql, $params);
                    $sql .= $this->dialect->in($list);
                    $params[] = $this->dialect->list($list);
                    if (\count($list) < \count($values)) {
                        $sql .= ' OR ';
                        $this->render($part[2], $slots, $sql, $params);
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
    private function values(mixed $value, array $source): array
    {
        return 'entity' === $source[0] ? Converter::key($value, $source[1], $this->dialect) : Converter::values($value, Metadata::for($source[1]), $source[2], $this->dialect);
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
    private function tuples(array $columns, array $types, string $entity, string $null, mixed $list, string &$sql, array &$params): void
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
        $keys = array_map(fn (mixed $value) => null === $value ? null : Converter::key($value, $entity, $this->dialect), array_values((array) $list));
        $found = array_values(array_filter($keys, \is_array(...)));
        $sql .= '('.$this->dialect->tuples($columns, $types, $found, $params).(\count($found) < \count($keys) ? " OR $null IS NULL)" : ')');
    }

    /**
     * The elements that are null are set apart: they would make the condition unknown, and PHP finds a null among them.
     *
     * @param array{string, list<mixed>} $subquery
     * @param list<string|array<mixed>>  $subject
     * @param list<mixed>                $slots
     * @param list<mixed>                $params
     */
    private function inSubquery(array $subquery, array $subject, bool $nullable, array $slots, string &$sql, array &$params): void
    {
        [$select, $values] = $subquery;
        $sql .= '(';
        $this->render($subject, $slots, $sql, $params);
        $select = $this->dialect->subquery($select, 'q', ['v']);
        $sql .= " IN (SELECT v FROM $select WHERE v IS NOT NULL)";
        array_push($params, ...$values);
        if ($nullable) {
            $sql .= ' OR (';
            $this->render($subject, $slots, $sql, $params);
            $sql .= " IS NULL AND EXISTS (SELECT 1 FROM $select WHERE v IS NULL))";
            array_push($params, ...$values);
        }
        $sql .= ')';
    }

    private static function duration(mixed $text): Duration
    {
        return (\is_string($text) ? Duration::parse($text) : null) ?? throw new InvalidArgumentException(\sprintf("modify() only takes durations in a query, such as '+1 month' or '-2 days 6 hours', %s given", \is_string($text) ? "'$text'" : get_debug_type($text)));
    }

    /**
     * Adds a duration to a local time, as modify(). The months are added to the start of the month, then the rest of the
     * date: January 31 plus one month is March 3 in PHP, and February 28 in PostgreSQL.
     *
     * @param list<string|array<mixed>> $local
     * @param list<mixed>               $slots
     * @param list<mixed>               $params
     */
    private function shift(array $local, mixed $text, array $slots, string &$sql, array &$params): void
    {
        $duration = self::duration($text);
        $sql .= '(';
        if (0 !== $duration->months) {
            $sql .= "DATE_TRUNC('month', ";
            $this->render($local, $slots, $sql, $params);
            $sql .= ') + CAST(? AS INTERVAL) + (';
            $params[] = $duration->months.' months';
            $this->render($local, $slots, $sql, $params);
            $sql .= " - DATE_TRUNC('month', ";
            $this->render($local, $slots, $sql, $params);
            $sql .= '))';
        } else {
            $this->render($local, $slots, $sql, $params);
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
    private function substring(array $subject, array $start, ?array $length, array $slots, string &$sql, array &$params): void
    {
        $number = function (?array $argument, int $number) use (&$params): string {
            if (null === ($argument['slot'] ?? null)) {
                return (string) $number;
            }
            $params[] = $number;

            return $this->dialect->integer();
        };
        $from = self::integer($start, $slots) ?? 0;
        $count = self::integer($length, $slots);
        $cut = null !== $count && (0 > $count || 0 > $from);
        if (null !== $count && 0 > $count && $this->dialect instanceof Mysql) {
            // its LEFT() has no negative length: what is left of the text is counted
            $text = '';
            $own = [];
            $this->substring($subject, $start, null, $slots, $text, $own);
            $sql .= "LEFT($text, GREATEST(CHAR_LENGTH($text) - ?, 0))";
            array_push($params, ...$own, ...$own, ...[-$count]);

            return;
        }
        $sql .= ($cut ? 'LEFT(' : '').(0 > $from ? 'RIGHT(' : 'SUBSTRING(');
        $this->render($subject, $slots, $sql, $params);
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

        return null === $value || \is_int($value) ? $value : throw new InvalidArgumentException(\sprintf('mb_substr() expects an int, %s given', get_debug_type($value)));
    }

    /** The characters given to trim(), where `a..z` is a range. */
    private static function characters(mixed $list): string
    {
        return (string) preg_replace_callback('/(.)\.\.(.)/s', static fn (array $m) => \ord($m[1]) <= \ord($m[2]) ? implode('', array_map(chr(...), range(\ord($m[1]), \ord($m[2])))) : $m[0], \is_string($list) ? $list : '');
    }

    private static function escapeLike(mixed $value): string
    {
        // PostgreSQL: backslash is the default LIKE escape character
        return addcslashes(self::text($value), '%_\\');
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) || \is_int($value) || \is_float($value) ? (string) $value : throw new InvalidArgumentException(\sprintf('A LIKE pattern must be a string, %s given', get_debug_type($value)));
    }
}
