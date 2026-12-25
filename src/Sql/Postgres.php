<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

/** @internal */
final class Postgres implements Dialect
{
    public function driver(): string
    {
        return 'pgsql';
    }

    public function connect(\PDO $pdo, bool $opened): void
    {
        if ($opened && true === (bool) $pdo->getAttribute(\PDO::ATTR_PERSISTENT)) {
            $pdo->exec('DISCARD ALL'); // used by another request before
        }
    }

    public function translator(Metadata|array $root, string $alias = 't0', bool $filters = true): SqlTranslator
    {
        return new SqlTranslator($root, $alias, $filters);
    }

    public function value(mixed $value, ?string $sqlType = null): mixed
    {
        return Converter::toDb($value);
    }

    /** @param list<mixed> $params */
    public function statement(string $sql, array $params): string
    {
        return $sql;
    }

    public function type(string $phpType, ?string $sqlType): string
    {
        return $phpType;
    }

    public function json(string $sql, bool $negated): string
    {
        return $sql.($negated ? ' <> ?' : ' = ?');
    }

    /** PostgreSQL reads an offset such as +02:00 the other way round, as POSIX does. */
    public function zone(\DateTimeZone $zone): string
    {
        $name = $zone->getName();

        return 1 === preg_match('/^[+-]\d/', $name) ? strtr($name, '+-', '-+') : $name;
    }

    public function integer(): string
    {
        return 'CAST(? AS INTEGER)';
    }

    public function in(array $values): string
    {
        return ' = ANY(?)';
    }

    public function list(array $values): string
    {
        return Converter::toArray($values);
    }

    public function tuples(array $columns, array $types, array $rows, array &$params): string
    {
        foreach (array_keys($columns) as $i) {
            $params[] = Converter::toArray(array_column($rows, $i));
        }

        return \sprintf('(%s) IN (SELECT * FROM unnest(%s))', implode(', ', $columns), implode(', ', array_map(static fn (string $type) => "?::{$type}[]", $types)));
    }

    public function subquery(string $select, string $alias, array $columns): string
    {
        return "($select) AS $alias (".implode(', ', $columns).')';
    }

    public function sort(string $sql, array $own, bool $descending, bool $nullable, array &$params): string
    {
        array_push($params, ...$own);

        return $sql.($descending ? ' DESC' : ' ASC');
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
        return (null === $limit ? '' : ' LIMIT '.$limit).(0 < $offset ? ' OFFSET '.$offset : '');
    }

    public function lock(bool $share, bool $skipLocked, bool $noWait): string
    {
        return ($share ? ' FOR SHARE' : ' FOR UPDATE').' OF t0'.($skipLocked ? ' SKIP LOCKED' : '').($noWait ? ' NOWAIT' : '');
    }

    public function lockNotAvailable(\PDOException $e, string $sql): bool
    {
        return '55P03' === $e->getCode();
    }

    /** The rows of RETURNING are in the order of the ones of VALUES. */
    public function insertedRows(int $columns): int
    {
        return intdiv($this->maxParameters(), max(1, $columns));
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

    /** The parameters of a statement are numbered with 16 bits. */
    public function maxParameters(): int
    {
        return 65_535;
    }

    public function streams(): bool
    {
        return false;
    }

    public function needsStoredCode(string $feature): void
    {
    }
}
