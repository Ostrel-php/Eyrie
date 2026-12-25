<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Mapping\Metadata;

/**
 * What differs from one database to the other, apart from the translation of the closures: see SqlTranslator and
 * SqliteTranslator.
 *
 * @phpstan-type Results array<int|string, array{sql: string, type: ?string}>
 *
 * @internal
 */
interface Dialect
{
    /** The name of the PDO driver, or `mariadb`, which has the one of MySQL. */
    public function driver(): string;

    /**
     * Prepares a connection.
     *
     * @param bool $opened by Eyrie: the session of the one that the application gives is left as it is
     */
    public function connect(\PDO $pdo, bool $opened): void;

    /**
     * @param Metadata|Results $root    what the closure receives
     * @param string           $alias   the alias of the entity received
     * @param bool             $filters false for the condition of a filter, whose joins and subqueries are not filtered
     */
    public function translator(Metadata|array $root, string $alias = 't0', bool $filters = true): SqlTranslator;

    /**
     * A value of PHP as a parameter.
     *
     * @param string|null $sqlType the type given by #[Column], which tells how a date is stored
     */
    public function value(mixed $value, ?string $sqlType = null): mixed;

    /**
     * The statement to run with these parameters.
     *
     * @param list<mixed> $params
     */
    public function statement(string $sql, array $params): string;

    /** The type that reads a value into a property: see Converter::fromDb(). */
    public function type(string $phpType, ?string $sqlType): string;

    /** A JSON column compared with a parameter. */
    public function json(string $sql, bool $negated): string;

    /** The name of a time zone of PHP, as the database reads it. */
    public function zone(\DateTimeZone $zone): string;

    /** A parameter given to a function that expects an integer. */
    public function integer(): string;

    /**
     * The condition on a value, written after it, with the parameter of list().
     *
     * @param array<mixed> $values the ones given to list()
     */
    public function in(array $values): string;

    /**
     * The values of in(), in a single parameter: no limit on their number, and the same SQL for every number.
     *
     * @param array<mixed> $values values without null, already converted by value()
     */
    public function list(array $values): string;

    /**
     * The condition on several columns, whose values are among the ones of a list.
     *
     * @param list<string>      $columns
     * @param list<string>      $types   the ones of the columns, on PostgreSQL
     * @param list<list<mixed>> $rows    converted by value()
     * @param list<mixed>       $params
     */
    public function tuples(array $columns, array $types, array $rows, array &$params): string;

    /**
     * A subquery of FROM, with the names of its columns.
     *
     * @param list<string> $columns
     */
    public function subquery(string $select, string $alias, array $columns): string;

    /**
     * An item of ORDER BY, where null comes after every value.
     *
     * @param list<mixed> $own      the parameters of the sorted value
     * @param bool        $nullable whether it can be null
     * @param list<mixed> $params
     */
    public function sort(string $sql, array $own, bool $descending, bool $nullable, array &$params): string;

    /** The average of a column, as a floating point number. */
    public function average(string $sql): string;

    /** The start of an EXISTS written in the ON clause of a join, up to its FROM. */
    public function exists(): string;

    /** The condition on the keys of rows to change, from a query that may read the same table. */
    public function among(string $keys, string $select): string;

    /** Whether the condition of a statement that changes a table cannot read this table. */
    public function refusesItself(string $where, string $table): bool;

    public function page(?int $limit, int $offset): string;

    /** The clause that locks the rows of a SELECT. */
    public function lock(bool $share, bool $skipLocked, bool $noWait): string;

    /** Whether the error tells that a row could not be locked at once, by a SELECT ending with NOWAIT. */
    public function lockNotAvailable(\PDOException $e, string $sql): bool;

    /** The number of rows inserted at once by a statement that gives their keys. */
    public function insertedRows(int $columns): int;

    /** Whether a statement, `INSERT` or `UPDATE`, returns the columns that the database computed. */
    public function returns(string $statement): bool;

    /** What follows INSERT INTO for a row of default values. */
    public function defaults(): string;

    /**
     * What follows the values of an INSERT, for a row whose key exists: the columns given take the new values, and the
     * row is left unchanged when there are none.
     *
     * @param non-empty-list<string> $key     the columns of a unique key
     * @param string|null            $where   the condition of a partial unique index
     * @param list<string>           $updated
     */
    public function conflict(array $key, ?string $where, array $updated): string;

    /** The statement that adds the links that do not exist, with two parameters for each. */
    public function link(string $table, string $column, string $targetColumn, int $count): string;

    public function maxParameters(): int;

    /** Whether the driver gives the rows of a result one by one, without a cursor. */
    public function streams(): bool;

    /** Refuses a feature that needs code stored in the database, when it has none. */
    public function needsStoredCode(string $feature): void;
}
