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
    /** The name of the PDO driver. */
    public function driver(): string;

    /**
     * Prepares a connection.
     *
     * @param bool $opened by Eyrie: the session of the one that the application gives is left as it is
     */
    public function connect(\PDO $pdo, bool $opened): void;

    /** @param Metadata|Results $root what the closure receives */
    public function translator(Metadata|array $root): SqlTranslator;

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

    /** The condition on a value, written after it, with the parameter of list(). */
    public function in(): string;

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
     * The direction of a sort, where null comes after every value.
     *
     * @param bool $nullable whether the sorted value can be null
     */
    public function direction(bool $descending, bool $nullable): string;

    public function page(?int $limit, int $offset): string;

    /** The clause that locks the rows of a SELECT. */
    public function lock(bool $skipLocked): string;

    /** The number of rows inserted at once by a statement that returns their keys. */
    public function insertedRows(int $columns): int;

    public function maxParameters(): int;

    /** Whether the driver gives the rows of a result one by one, without a cursor. */
    public function streams(): bool;

    /** Refuses a feature that needs code stored in the database, when it has none. */
    public function needsStoredCode(string $feature): void;
}
