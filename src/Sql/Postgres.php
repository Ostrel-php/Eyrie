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

    public function translator(Metadata|array $root): SqlTranslator
    {
        return new SqlTranslator($root);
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

    public function in(): string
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

    public function direction(bool $descending, bool $nullable): string
    {
        return $descending ? ' DESC' : ' ASC';
    }

    public function page(?int $limit, int $offset): string
    {
        return (null === $limit ? '' : ' LIMIT '.$limit).(0 < $offset ? ' OFFSET '.$offset : '');
    }

    public function lock(bool $skipLocked): string
    {
        return ' FOR UPDATE OF t0'.($skipLocked ? ' SKIP LOCKED' : '');
    }

    /** The rows of RETURNING are in the order of the ones of VALUES. */
    public function insertedRows(int $columns): int
    {
        return intdiv($this->maxParameters(), max(1, $columns));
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
