<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Expression as E;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

/**
 * Expression tree -> SQL of MySQL and MariaDB, in the session of Mysql::connect().
 *
 * @phpstan-import-type Parts from SqlTranslator
 *
 * @internal
 */
final class MysqlTranslator extends SqlTranslator
{
    protected const string DOUBLE = 'DOUBLE';

    public function __construct(Metadata|array $root, private readonly Mysql $dialect, string $alias = 't0', bool $filters = true)
    {
        parent::__construct($root, $alias, $filters);
    }

    /** The letters of format() for DATE_FORMAT(). */
    private const array LETTERS = [
        'd' => '%d', 'D' => '%a', 'j' => '%e', 'l' => '%W', 'W' => '%v', 'F' => '%M', 'm' => '%m', 'M' => '%b', 'n' => '%c', 'o' => '%x',
        'Y' => '%Y', 'y' => '%y', 'A' => '%p', 'g' => '%l', 'G' => '%k', 'h' => '%h', 'H' => '%H', 'i' => '%i', 's' => '%s', 'u' => '%f',
    ];

    protected function native(E\Call $n): array
    {
        if (!\in_array($n->function, ['trim', 'ltrim', 'rtrim'], true)) {
            return parent::native($n);
        }
        $characters = $n->args[1] ?? null;
        // TRIM() removes one text, and not the characters of a list
        $pattern = $characters instanceof E\Captured ? [['p', $characters->slot, $n->function]] : "'".addcslashes(self::pattern($n->function, " \n\r\t\v"), '\\')."'";

        return self::merge('REGEXP_REPLACE(', $this->expression($n->args[0]), ', ', $pattern, ", '')");
    }

    /** The regular expression that finds what trim() removes. */
    public static function pattern(string $function, string $characters): string
    {
        $class = '['.preg_replace_callback('/./su', static fn (array $m) => \sprintf('\x{%X}', mb_ord($m[0])), $characters).']+';

        return match ($function) {
            'ltrim' => '\A'.$class,
            'rtrim' => $class.'\z',
            default => '\A'.$class.'|'.$class.'\z',
        };
    }

    protected function hint(E\Node $n): ?string
    {
        $isText = $n instanceof E\Binary && E\Op::Concat === $n->op || $n instanceof E\Call && \in_array($n->function, ['lower', 'asciiLower', 'upper', 'asciiUpper', 'trim', 'ltrim', 'rtrim', 'substring', 'format'], true);

        return parent::hint($n) ?? Converter::hint($isText ? 'string' : $this->type($n), null);
    }

    protected function read(E\Node $n): ?string
    {
        $type = $this->type($n);

        return null === $type ? null : $this->dialect->type($type, $this->localType($n));
    }

    protected function same(string|array $left, string|array $right, bool $negated): array
    {
        return self::merge($negated ? '(NOT (' : '(', $left, ' <=> ', $right, $negated ? '))' : ')');
    }

    protected function average(array $value): array
    {
        return self::merge('AVG(', $value, ' + 0e0)');
    }

    /**
     * MySQL assigns from left to right: a column read after its own assignment would give its new value. The columns that the
     * others read are assigned last. When two of them read each other, the new values come from a derived table, which reads
     * the whole table.
     */
    protected function set(Metadata $meta, array $values): array
    {
        $reads = array_map(static fn (array $value) => serialize($value[1]), $values);
        $ordered = [];
        $left = $values;
        while ([] !== $left) {
            $next = array_find_key($left, static fn (array $value, int $i) => !array_any($left, static fn (array $other, int $j) => $i !== $j && str_contains($reads[$j], "t0.\"$value[0]\"")));
            if (null === $next) {
                break;
            }
            $ordered[] = $left[$next];
            unset($left[$next]);
        }
        if ([] === $left) {
            return parent::set($meta, $ordered);
        }
        $keys = array_values($meta->keyColumns());
        $select = implode(', ', array_map(static fn (string $column, int $i) => "t0.\"$column\" AS k$i", $keys, array_keys($keys)));
        $set = [];
        foreach ($values as $i => [$column, $value]) {
            $select = self::merge($select, ', ', $value, " AS v$i");
            $set[] = "t0.\"$column\" = s.v$i";
        }

        return self::merge(
            ' JOIN (SELECT ', $select, " FROM \"{$meta->table}\" t0) s ON ",
            implode(' AND ', array_map(static fn (string $column, int $i) => "s.k$i = t0.\"$column\"", $keys, array_keys($keys))),
            ' SET '.implode(', ', $set),
        );
    }

    /** A column without time zone has the local time of PHP, and the other ones the time of UTC: MySQL does not know which. */
    protected function comparable(E\Node $left, E\Node $right): array
    {
        $isMixed = !$left instanceof E\Captured && !$right instanceof E\Captured && $this->isDate($left) && $this->isDate($right) && (null === $this->localType($left)) !== (null === $this->localType($right));

        if ($isMixed) {
            return [$this->instant($left), $this->instant($right)];
        }
        [$l, $r] = parent::comparable($left, $right);
        $isNumber = static fn (E\Node $n): bool => $n instanceof E\Literal && (\is_int($n->value) || \is_float($n->value));

        return [$isNumber($left) && 'text' === $this->hint($right) ? self::merge("'", $l, "'") : $l, $isNumber($right) && 'text' === $this->hint($left) ? self::merge("'", $r, "'") : $r];
    }

    protected function assigned(E\Node $value, ?string $sqlType): array
    {
        if ($value instanceof E\Captured || !$this->isDate($value) || (null === $this->localType($value)) === (null === self::zoneless($sqlType))) {
            return parent::assigned($value, $sqlType);
        }

        return null === self::zoneless($sqlType) ? $this->instant($value) : $this->local($value)[0];
    }

    protected function dateType(bool $local): string
    {
        return 'DATETIME(6)';
    }

    protected function atZone(array $date, array $zone, bool $toLocal): array
    {
        return $toLocal ? self::merge('CONVERT_TZ(', $date, ", '+00:00', ", $zone, ')') : self::merge('CONVERT_TZ(', $date, ', ', $zone, ", '+00:00')");
    }

    /** The months are added to the start of the month, then the rest of the date: January 31 plus one month is March 3 in PHP. */
    protected function shifted(array $local, int $slot): array
    {
        $month = self::merge('CAST(DATE_FORMAT(', $local, ", '%Y-%m-01') AS DATETIME(6))");

        return self::merge(
            'DATE_ADD(DATE_ADD(DATE_ADD(DATE_ADD(', $month, ', INTERVAL ', [['p', $slot, 'months']], ' MONTH), INTERVAL TIMESTAMPDIFF(MICROSECOND, ', $month, ', ', $local, ') MICROSECOND), INTERVAL ',
            [['p', $slot, 'days']], ' DAY), INTERVAL ', [['p', $slot, 'seconds']], ' SECOND)',
        );
    }

    protected function daysBetween(array $from, array $to): array
    {
        return self::merge('ABS(TIMESTAMPDIFF(DAY, ', $from, ', ', $to, '))');
    }

    protected function formatted(array $local, string $format): array
    {
        DateFormat::toChar($format); // the same letters on every database
        $pieces = [];
        $pattern = '';
        for ($i = 0, $length = \strlen($format); $i < $length; ++$i) {
            $letter = $format[$i];
            $other = match ($letter) {
                'N' => self::merge('WEEKDAY(', $local, ') + 1'),
                'a' => self::merge('LOWER(DATE_FORMAT(', $local, ", '%p'))"),
                'v' => self::merge('LEFT(DATE_FORMAT(', $local, ", '%f'), 3)"),
                default => null,
            };
            if (null !== $other) {
                array_push($pieces, ...'' === $pattern ? [] : [self::merge('DATE_FORMAT(', $local, ", '$pattern')")], ...[$other]);
                $pattern = '';
                continue;
            }
            $escaped = '\\' === $letter && $i + 1 < $length;
            $pattern .= !$escaped && isset(self::LETTERS[$letter]) ? self::LETTERS[$letter] : strtr($escaped ? $format[++$i] : $letter, ['%' => '%%', "'" => "''", '\\' => '\\\\']);
        }
        if ('' !== $pattern || [] === $pieces) {
            $pieces[] = self::merge('DATE_FORMAT(', $local, ", '$pattern')");
        }
        if (1 === \count($pieces)) {
            return self::merge('CONCAT(', $pieces[0], ", '')"); // a text, also for a single number
        }
        $parts = ['CONCAT('];
        foreach ($pieces as $i => $piece) {
            $parts = self::merge($parts, 0 === $i ? '' : ', ', $piece);
        }

        return self::merge($parts, ')');
    }

    /** A text extracted from JSON has another collation, which cannot be compared. */
    protected function databaseFunction(E\DatabaseFunction $n): array
    {
        $parts = parent::databaseFunction($n);

        return 'string' === $n->type ? self::merge('(', $parts, ' COLLATE '.$this->dialect->collation().')') : $parts;
    }
}
