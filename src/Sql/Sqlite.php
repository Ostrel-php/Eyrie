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
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\ColumnType;

/**
 * SQLite runs in the process of PHP: the functions that its SQL lacks are the ones of PHP, with the same results (ADR 0022).
 *
 * @internal
 */
final class Sqlite implements Dialect
{
    /** The version of Debian 12. */
    private const string VERSION = '3.40.0';

    /** @var array<string, \ReflectionFunctionAbstract> bounded by the number of functions with #[SqlFunction] */
    private static array $functions = [];

    public function driver(): string
    {
        return 'sqlite';
    }

    public function connect(\PDO $pdo, bool $opened): void
    {
        $version = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        if (!\is_string($version) || version_compare($version, self::VERSION, '<')) {
            throw new LogicException(\sprintf('Eyrie needs SQLite %s or later, this one is %s', self::VERSION, \is_string($version) ? $version : 'unknown'));
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
        /** @var array<string, \Closure(string, int|float|string|null...): (int|string|null)> $texts */
        $texts = [
            'lower' => mb_strtolower(...),
            'upper' => mb_strtoupper(...),
            'trim' => trim(...),
            'ltrim' => ltrim(...),
            'rtrim' => rtrim(...),
            'substring' => mb_substr(...),
            'position' => static fn (string $text, string $needle, int $offset = 0): ?int => false === ($position = mb_strpos($text, $needle, $offset)) ? null : $position,
            'ends_with' => static fn (string $text, string $end): int => (int) str_ends_with($text, $end),
            'text' => static fn (string $text): string => $text,
            'date' => static fn (string $date, ?string $sqlType = null): string => self::date(self::read($date), $sqlType),
            'modify' => static fn (string $date, string $modifier, string $zone): string => self::date(self::read($date, $zone)->modify($modifier)),
            'format' => static fn (string $date, string $format, string $zone): string => self::read($date, $zone)->format($format),
            'days' => static fn (string $from, string $to, string $zone, string $other): int => (int) self::read($from, $zone)->diff(self::read($to, $other))->days,
        ];
        foreach ($texts as $name => $function) {
            self::register($pdo, 'eyrie_'.$name, static fn (int|float|string|null $text, int|float|string|null ...$arguments): int|string|null => null === $text ? null : $function((string) $text, ...$arguments), true);
        }
        self::register($pdo, 'eyrie_sqrt', static fn (int|float|null $number): ?float => null === $number ? null : sqrt($number), true);
        self::register($pdo, 'eyrie_call', self::call(...), false);
    }

    private static function register(\PDO $pdo, string $name, \Closure $function, bool $deterministic): void
    {
        $flags = $deterministic ? \Pdo\Sqlite::DETERMINISTIC : 0;
        // `new \PDO('sqlite:...')` has no other method, deprecated since PHP 8.5
        $pdo instanceof \Pdo\Sqlite ? $pdo->createFunction($name, $function, -1, $flags) : @$pdo->sqliteCreateFunction($name, $function, -1, $flags);
    }

    /**
     * Runs the body of a function with #[SqlFunction]. The other functions are refused: any SQL of the connection can
     * call this one.
     */
    private static function call(string $name, int|float|string|null ...$arguments): int|float|string|null
    {
        $function = self::$functions[$name] ??= SqliteTranslator::callable($name) ?? throw new LogicException("$name has no #[SqlFunction]");
        $values = [];
        foreach ($function->getParameters() as $i => $parameter) {
            $type = $parameter->getType();
            foreach ($parameter->isVariadic() ? \array_slice($arguments, $i) : (\array_key_exists($i, $arguments) ? [$arguments[$i]] : []) as $argument) {
                if (null === $argument && null !== $type && !$type->allowsNull()) {
                    return null; // as most functions of PostgreSQL
                }
                $values[] = $type instanceof \ReflectionNamedType ? Converter::fromDb($argument, $type->getName()) : $argument;
            }
        }
        $result = new self()->value($function instanceof \ReflectionMethod ? $function->invoke(null, ...$values) : ($function instanceof \ReflectionFunction ? $function->invoke(...$values) : null));

        return \is_bool($result) ? (int) $result : (null === $result || \is_scalar($result) ? $result : throw new LogicException("$name returned a ".get_debug_type($result).', which cannot be used in a query'));
    }

    public function translator(Metadata|array $root, string $alias = 't0', bool $filters = true): SqlTranslator
    {
        return new SqliteTranslator($root, $alias, $filters);
    }

    public function value(mixed $value, ?string $sqlType = null): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return self::date($value, $sqlType);
        }
        if (\is_array($value) && 'json' !== strtolower($sqlType ?? '')) {
            return Converter::toDb(self::sorted($value));
        }
        if (\is_object($value) && !$value instanceof \BackedEnum && null !== $type = Converter::valueType($value::class)) {
            return $this->value(($type->to)($value), $sqlType);
        }

        return Converter::toDb($value);
    }

    /**
     * An array with its keys in the order of JSONB: two equal ones have the same text, as `==` in PHP.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        if (!array_is_list($value)) {
            uksort($value, static fn (int|string $a, int|string $b) => [\strlen((string) $a), (string) $a] <=> [\strlen((string) $b), (string) $b]);
        }

        return array_map(static fn (mixed $item) => \is_array($item) ? self::sorted($item) : $item, $value);
    }

    /**
     * A date as it is stored: in UTC with a fixed length, so that the order of the texts is the one of time. A column that
     * has no time zone on PostgreSQL holds the local time of the date.
     */
    public static function date(\DateTimeInterface $date, ?string $sqlType = null): string
    {
        return match (null === $sqlType ? '' : ColumnType::base(ColumnType::normalize($sqlType))) {
            'date' => $date->format('Y-m-d'),
            'timestamp without time zone' => $date->format('Y-m-d H:i:s.u'),
            'time without time zone' => $date->format('H:i:s.u'),
            default => \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
        };
    }

    /** A date without time zone is a local one, as PHP reads it. */
    private static function read(string $date, ?string $zone = null): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date)->setTimezone(null === $zone ? Converter::zone() : new \DateTimeZone($zone));
    }

    /**
     * PDO sends a float as a text, which SQLite does not compare with a computed number.
     *
     * @param list<mixed> $params
     */
    public function statement(string $sql, array $params): string
    {
        if (!array_any($params, static fn (mixed $value) => \is_float($value))) {
            return $sql;
        }
        $i = 0;

        return (string) preg_replace_callback('/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|--[^\n]*|\/\*.*?\*\/|\?/s', static function (array $m) use ($params, &$i): string {
            return '?' === $m[0] && \is_float($params[$i++] ?? null) ? 'CAST(? AS REAL)' : $m[0];
        }, $sql);
    }

    public function type(string $phpType, ?string $sqlType): string
    {
        return $phpType;
    }

    public function json(string $sql, bool $negated): string
    {
        return $sql.($negated ? ' <> ?' : ' = ?');
    }

    public function zone(\DateTimeZone $zone): string
    {
        return $zone->getName();
    }

    public function integer(): string
    {
        return '?';
    }

    public function in(array $values): string
    {
        return ' IN (SELECT value FROM json_each(?))';
    }

    public function list(array $values): string
    {
        return json_encode(array_map(static fn (mixed $value): int|float|string => match (true) {
            \is_int($value), \is_float($value), \is_string($value) => $value,
            \is_bool($value) => (int) $value,
            $value instanceof \Stringable => (string) $value,
            default => throw new InvalidArgumentException(\sprintf('A list can only hold scalars, enums and dates, %s given', get_debug_type($value))),
        }, array_values($values)), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
    }

    public function tuples(array $columns, array $types, array $rows, array &$params): string
    {
        $params[] = json_encode($rows, \JSON_THROW_ON_ERROR);

        return \sprintf('(%s) IN (SELECT %s FROM json_each(?))', implode(', ', $columns), implode(', ', array_map(static fn (int $i) => "value ->> $i", array_keys($columns))));
    }

    /** SQLite only names the columns of a WITH. */
    public function subquery(string $select, string $alias, array $columns): string
    {
        return "(WITH $alias (".implode(', ', $columns).") AS ($select) SELECT * FROM $alias) AS $alias";
    }

    /** For SQLite, null is the smallest value. */
    public function sort(string $sql, array $own, bool $descending, bool $nullable, array &$params): string
    {
        array_push($params, ...$own);

        return $sql.($descending ? ($nullable ? ' DESC NULLS FIRST' : ' DESC') : ($nullable ? ' ASC NULLS LAST' : ' ASC'));
    }

    public function average(string $sql): string
    {
        return "AVG($sql)";
    }

    public function exists(): string
    {
        return 'EXISTS (SELECT 1';
    }

    public function among(string $keys, string $select): string
    {
        return "($keys) IN ($select)";
    }

    public function refusesItself(string $where, string $table): bool
    {
        return false;
    }

    public function page(?int $limit, int $offset): string
    {
        return (null === $limit ? (0 < $offset ? ' LIMIT -1' : '') : ' LIMIT '.$limit).(0 < $offset ? ' OFFSET '.$offset : '');
    }

    /** A single connection writes at a time, and a transaction that read a value changed since cannot write. */
    public function lock(bool $share, bool $skipLocked, bool $noWait): string
    {
        if ($skipLocked || $noWait) {
            throw new LogicException(\sprintf('%s(%s: true) needs PostgreSQL, MySQL or MariaDB: SQLite locks the whole database', $share ? 'forShare' : 'forUpdate', $skipLocked ? 'skipLocked' : 'noWait'));
        }

        return '';
    }

    public function lockNotAvailable(\PDOException $e, string $sql): bool
    {
        return false;
    }

    /** The rows of RETURNING come in any order: the keys could go to the wrong entities. */
    public function insertedRows(int $columns): int
    {
        return 1;
    }

    public function returns(string $statement): bool
    {
        return true;
    }

    public function defaults(): string
    {
        return 'DEFAULT VALUES';
    }

    public function conflict(array $key, ?string $where, array $updated): string
    {
        return \sprintf(
            'ON CONFLICT ("%s")%s DO %s',
            implode('", "', $key),
            null === $where ? '' : " WHERE $where",
            [] === $updated ? 'NOTHING' : 'UPDATE SET '.implode(', ', array_map(static fn (string $column) => "\"$column\" = EXCLUDED.\"$column\"", $updated)),
        );
    }

    public function link(string $table, string $column, string $targetColumn, int $count): string
    {
        return \sprintf('INSERT INTO "%s" ("%s", "%s") VALUES %s ON CONFLICT DO NOTHING', $table, $column, $targetColumn, implode(', ', array_fill(0, $count, '(?, ?)')));
    }

    public function maxParameters(): int
    {
        return 32_766;
    }

    public function streams(): bool
    {
        return true;
    }

    public function needsStoredCode(string $feature): void
    {
        throw new LogicException("$feature needs PostgreSQL: SQLite has no stored code");
    }
}
