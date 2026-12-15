<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/** @internal */
final class Table
{
    /** @var array<string, Column> by name */
    public array $columns = [];
    /** @var list<string> */
    public array $primaryKey = [];
    /** @var list<array{columns: list<string>, unique: bool}> */
    public array $indexes = [];
    /** @var array<string, array{table: string, column: string, cascade: bool}> by column; cascade deletes the rows with their target */
    public array $foreignKeys = [];
    /** @var array<string, string> CREATE TRIGGER statements, by name */
    public array $triggers = [];

    public function __construct(public readonly string $name)
    {
    }

    /**
     * Whether an index, or the primary key, already does the work of the given one.
     *
     * @param list<string> $columns
     */
    public function hasIndex(array $columns, bool $unique): bool
    {
        foreach ([['columns' => $this->primaryKey, 'unique' => true], ...$this->indexes] as $index) {
            if ($unique ? $index['unique'] && $index['columns'] === $columns : \array_slice($index['columns'], 0, \count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    /** Removes a column, with its foreign key and the indexes using it. */
    public function forget(string $column): void
    {
        unset($this->columns[$column], $this->foreignKeys[$column]);
        $this->indexes = array_values(array_filter($this->indexes, static fn (array $index) => !\in_array($column, $index['columns'], true)));
    }

    /** @param list<string> $columns */
    public function addIndex(array $columns, bool $unique): void
    {
        if (!$this->hasIndex($columns, $unique)) {
            $this->indexes[] = ['columns' => $columns, 'unique' => $unique];
        }
    }
}
