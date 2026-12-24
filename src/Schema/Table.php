<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Mapping\Trigger;

/** @internal */
final class Table
{
    /** @var array<string, Column> by name */
    public array $columns = [];
    /** @var list<string> */
    public array $primaryKey = [];
    /** @var list<array{columns: list<string>, unique: bool}> */
    public array $indexes = [];
    /** @var array<string, array{columns: list<string>, sql: string}> CREATE INDEX statements of the ones with options, by name: it tells what they are */
    public array $customIndexes = [];
    /** @var array<string, array{columns: list<string>, unique: bool, constraint: bool, custom: bool}> indexes of the database by name; custom: with options */
    public array $existing = [];
    /** Name of the constraint of the primary key in the database. */
    public ?string $primaryKeyName = null;
    /** @var list<array{table: string, columns: non-empty-array<string, string>, cascade: bool}> the columns of the target by column; cascade deletes the rows with their target */
    public array $foreignKeys = [];
    /** @var list<string> columns whose value is computed by the database without a known expression: by a trigger */
    public array $computed = [];
    /** @var array<string, Trigger> by name */
    public array $triggers = [];
    /** @var list<string> mapping choices to review, reported by eyrie:schema:check */
    public array $warnings = [];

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
        unset($this->columns[$column]);
        $this->foreignKeys = array_values(array_filter($this->foreignKeys, static fn (array $key) => !isset($key['columns'][$column])));
        $this->indexes = array_values(array_filter($this->indexes, static fn (array $index) => !\in_array($column, $index['columns'], true)));
        $this->customIndexes = array_filter($this->customIndexes, static fn (array $index) => !\in_array($column, $index['columns'], true));
    }

    /** @param list<string> $columns */
    public function addIndex(array $columns, bool $unique): void
    {
        if (!$this->hasIndex($columns, $unique)) {
            $this->indexes[] = ['columns' => $columns, 'unique' => $unique];
        }
    }

    /**
     * Adds an index with options. PostgreSQL rewrites their SQL: the end of the name is a hash of the declared one, which
     * tells whether the index exists.
     *
     * @param list<string> $columns
     */
    public function addCustomIndex(array $columns, bool $unique, ?string $where, ?string $using, ?string $expression): void
    {
        $target = $expression ?? '"'.implode('", "', $columns).'"';
        $sql = (null === $using ? '' : "USING $using ")."($target)".(null === $where ? '' : " WHERE $where");
        $label = trim((string) preg_replace('/\W+/', '_', strtolower(implode('_', [$this->name, ...(null === $expression ? $columns : [$expression])]))), '_');
        $name = substr($label, 0, 54).'_'.substr(hash('sha256', ($unique ? 'UNIQUE ' : '').$sql), 0, 8);
        $this->customIndexes[$name] = ['columns' => $columns, 'sql' => \sprintf('CREATE %sINDEX "%s" ON "%s" %s;', $unique ? 'UNIQUE ' : '', $name, $this->name, $sql)];
    }

    /** Whether the database has an index with options, maybe named after a previous name of the table. */
    public function hasCustomIndex(string $name): bool
    {
        return array_any(array_keys($this->existing), static fn (string $existing) => str_ends_with($existing, substr($name, -9)));
    }
}
