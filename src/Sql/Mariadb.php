<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

/**
 * MariaDB, close to MySQL: what differs comes from trials on its versions with long-term support (ADR 0024).
 *
 * @internal
 */
final class Mariadb extends Mysql
{
    /** The first version that cancels the transaction of a statement whose row changed since it was read. */
    private const string SNAPSHOT = '11.6.2';

    public function driver(): string
    {
        return 'mariadb';
    }

    public function name(): string
    {
        return 'MariaDB';
    }

    public function collation(): string
    {
        return 'utf8mb4_nopad_bin';
    }

    protected function oldest(): string
    {
        return '10.11';
    }

    /** As on the other databases, such a statement finds the row as it is now: #[Version] then tells that it changed. */
    protected function session(string $version): string
    {
        return version_compare($version, self::SNAPSHOT, '<') ? '' : ', innodb_snapshot_isolation = OFF';
    }

    protected function zoneTool(): string
    {
        return 'mariadb-tzinfo-to-sql';
    }

    /** JSON is a text: the order of its keys and the writing of its numbers are put aside. */
    public function json(string $sql, bool $negated): string
    {
        return "JSON_NORMALIZE($sql) ".($negated ? '<>' : '=').' JSON_NORMALIZE(?)';
    }

    /** The columns of a derived table have no list of names before 11.7. */
    public function subquery(string $select, string $alias, array $columns): string
    {
        return new Sqlite()->subquery($select, $alias, $columns);
    }

    /** The rows of the joined tables are locked too: MariaDB has no OF, nor FOR SHARE. */
    public function lock(bool $share, bool $skipLocked, bool $noWait): string
    {
        return ($share ? ' LOCK IN SHARE MODE' : ' FOR UPDATE').($skipLocked ? ' SKIP LOCKED' : '').($noWait ? ' NOWAIT' : '');
    }

    /** NOWAIT gives the error of a lock timeout, which is left as it is without NOWAIT. */
    public function lockNotAvailable(\PDOException $e, string $sql): bool
    {
        return 1205 === ($e->errorInfo[1] ?? null) && str_ends_with($sql, ' NOWAIT');
    }

    public function returns(string $statement): bool
    {
        return 'INSERT' === $statement;
    }

    /** MariaDB has no alias of the inserted row. */
    public function conflict(array $key, ?string $where, array $updated): string
    {
        return [] === $updated
            ? parent::conflict($key, $where, $updated)
            : 'ON DUPLICATE KEY UPDATE '.implode(', ', array_map(static fn (string $column) => "\"$column\" = VALUE(\"$column\")", $updated));
    }

    protected function rows(int $count): string
    {
        return 'WITH v (a, b) AS (VALUES '.implode(', ', array_fill(0, $count, '(?, ?)')).') SELECT * FROM v';
    }
}
