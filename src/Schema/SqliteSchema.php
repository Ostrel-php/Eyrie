<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Database;
use Eyrie\Exception\MappingException;

/**
 * The tables of the entities on SQLite: created, or compared with the ones of a database. A table is STRICT, so that a
 * column refuses the values of another type.
 *
 * @internal
 */
final readonly class SqliteSchema
{
    /** The current time, as Sqlite::date() writes it. */
    private const string NOW = "strftime('%Y-%m-%d %H:%M:%f', 'now') || '000+00:00'";

    public function __construct(private Database $db)
    {
    }

    /**
     * SQLite checks the foreign keys when it writes: a table can refer to one that is created later.
     *
     * @return list<string>
     */
    public static function create(Table $table): array
    {
        if ([] !== $table->triggers || [] !== $table->computed) {
            throw new MappingException(\sprintf('The table "%s" has %s: it needs PostgreSQL, as SQLite has no stored code', $table->name, [] !== $table->triggers ? 'a trigger' : "a column computed by the database, \"{$table->computed[0]}\", without expression"));
        }
        $lines = array_map(static fn (Column $column) => self::definition($table, $column), array_values($table->columns));
        if (1 < \count($table->primaryKey)) {
            $lines[] = 'PRIMARY KEY ('.self::columns($table->primaryKey).')';
        }
        foreach ($table->indexes as $index) {
            if ($index['unique']) {
                $lines[] = 'UNIQUE ('.self::columns($index['columns']).')';
            }
        }
        foreach ($table->foreignKeys as $key) {
            $lines[] = self::foreignKey($key);
        }

        return [\sprintf("CREATE TABLE \"%s\" (\n    %s\n) STRICT;", $table->name, implode(",\n    ", $lines)), ...array_values(self::indexes($table))];
    }

    /**
     * What the database lacks for the entities to work: statements, or comments when the table must be created again.
     *
     * @param array<string, Table> $expected
     * @param list<string>         $ignored  patterns of columns
     *
     * @return list<string>
     */
    public function check(array $expected, array $ignored): array
    {
        $statements = [];
        foreach ($expected as $name => $table) {
            $actual = $this->read($name);
            if ([] === $actual->columns) {
                array_push($statements, ...self::create($table));
                continue;
            }
            $differences = [];
            foreach ($table->columns as $column) {
                if (array_any($ignored, static fn (string $pattern) => fnmatch($pattern, "$name.{$column->name}"))) {
                    $table->forget($column->name);
                    continue;
                }
                $current = $actual->columns[$column->name] ?? null;
                if (null !== $current) {
                    array_push($differences, ...self::differences($column, $current));
                } elseif ($column->nullable && null === $column->generated) {
                    $key = array_find($table->foreignKeys, static fn (array $key) => [$column->name] === array_keys($key['columns']));
                    $statements[] = \sprintf('ALTER TABLE "%s" ADD COLUMN %s%s;', $name, self::definition($table, $column), null === $key ? '' : self::references($key));
                } else {
                    $differences[] = "the column \"{$column->name}\" is missing";
                }
            }
            if ([] !== array_diff($table->primaryKey, $actual->primaryKey) || [] !== array_diff($actual->primaryKey, $table->primaryKey)) {
                $differences[] = 'its primary key is ('.self::columns($actual->primaryKey).'), and not ('.self::columns($table->primaryKey).')';
            }
            foreach ($table->foreignKeys as $key) {
                if ([] === array_diff_key($key['columns'], $actual->columns) && !array_any($actual->foreignKeys, static fn (array $current) => $current['table'] === $key['table'] && $current['columns'] == $key['columns'])) { // in another order, it is the same key
                    $differences[] = 'it lacks the constraint '.self::foreignKey($key);
                }
            }
            foreach ($table->indexes as $index) {
                if ($index['unique'] && !$actual->hasIndex($index['columns'], true)) {
                    $statements[] = \sprintf('CREATE UNIQUE INDEX "%s_%s_key" ON "%1$s" (%3$s);', $name, implode('_', $index['columns']), self::columns($index['columns']));
                }
            }
            foreach (self::indexes($table) as $index => $sql) {
                $columns = array_find($table->indexes, static fn (array $candidate) => self::name($table, $candidate['columns']) === $index)['columns'] ?? null;
                if (null === $columns ? !$actual->hasCustomIndex($index) : !$actual->hasIndex($columns, false)) {
                    $statements[] = $sql;
                }
            }
            if ([] !== $differences) {
                $statements[] = \sprintf('-- SQLite cannot change the table "%s", which must be created again: %s.', $name, implode('; ', $differences));
            }
        }

        return $statements;
    }

    /** @return list<string> */
    private static function differences(Column $column, Column $current): array
    {
        $type = self::type($column->type);

        return [
            ...$type === $current->type ? [] : ["\"{$column->name}\" is {$current->type}, and not $type"],
            ...$column->nullable === $current->nullable ? [] : ["\"{$column->name}\" ".($column->nullable ? 'cannot be null' : 'can be null')],
            ...null === $column->default || self::unwrap(self::expression($column)) === self::unwrap((string) $current->default) ? [] : ["the default value of \"{$column->name}\" is ".($current->default ?? 'missing')],
            ...(null === $column->generated) === (null === $current->generated) ? [] : ["\"{$column->name}\" is ".(null === $column->generated ? 'computed' : 'not computed').' by the database'],
        ];
    }

    /** A table of the database, without column when it does not exist. */
    private function read(string $name): Table
    {
        $table = new Table($name);
        $primary = $keys = [];
        foreach ($this->rows('SELECT name, type, "notnull", dflt_value, pk, hidden FROM pragma_table_xinfo(?) ORDER BY cid', $name) as [$column, $type, $notNull, $default, $key, $hidden]) {
            $table->columns[$column] = new Column($column, $type, '1' !== $notNull && '0' === $key, '' === $default ? null : $default, generated: '0' === $hidden ? null : '?');
            if ('0' !== $key) {
                $primary[(int) $key] = $column;
            }
        }
        ksort($primary);
        $table->primaryKey = array_values($primary);
        foreach ($this->rows('SELECT name, "unique", partial FROM pragma_index_list(?)', $name) as [$index, $unique, $partial]) {
            $columns = array_column($this->rows('SELECT name FROM pragma_index_info(?) ORDER BY seqno', $index), 0);
            $custom = '1' === $partial || \in_array('', $columns, true); // an expression has no name
            $table->existing[$index] = ['columns' => $columns, 'unique' => '1' === $unique, 'constraint' => false, 'custom' => $custom];
            if (!$custom) {
                $table->indexes[] = ['columns' => $columns, 'unique' => '1' === $unique];
            }
        }
        foreach ($this->rows('SELECT id, "table", "from", coalesce("to", \'\'), on_delete FROM pragma_foreign_key_list(?) ORDER BY id, seq', $name) as [$id, $target, $from, $to, $onDelete]) {
            $keys[$id] = ['table' => $target, 'columns' => [...$keys[$id]['columns'] ?? [], $from => $to], 'cascade' => 'CASCADE' === $onDelete];
        }
        $table->foreignKeys = array_values($keys);

        return $table;
    }

    /** @return list<array<int, string>> null is an empty string */
    private function rows(string $sql, string $name): array
    {
        return array_map(static fn (array $row) => array_map(strval(...), $row), $this->db->fetchAll($sql, [$name]));
    }

    private static function definition(Table $table, Column $column): string
    {
        if ($column->identity) {
            return "\"{$column->name}\" INTEGER PRIMARY KEY AUTOINCREMENT"; // without it, the key of the last deleted row is given again
        }

        return \sprintf('"%s" %s', $column->name, self::type($column->type))
            .($column->nullable ? '' : ' NOT NULL')
            .([$column->name] === $table->primaryKey ? ' PRIMARY KEY' : '')
            .(null === $column->default ? '' : ' DEFAULT '.self::expression($column))
            .(null === $column->generated ? '' : " GENERATED ALWAYS AS ({$column->generated}) STORED");
    }

    /** The type that stores the values of a PostgreSQL type. */
    private static function type(string $type): string
    {
        return match (ColumnType::base($type)) {
            'bigint', 'integer', 'smallint', 'boolean' => 'INTEGER',
            'double precision', 'real', 'numeric' => 'REAL',
            'bytea' => 'BLOB',
            default => 'TEXT',
        };
    }

    /** A default value. */
    private static function expression(Column $column): string
    {
        $default = (string) $column->default;
        if (\in_array(strtolower($default), ['now()', 'current_timestamp'], true)) {
            return '('.match (ColumnType::base($column->type)) {
                'date' => "date('now')",
                'timestamp without time zone' => "strftime('%Y-%m-%d %H:%M:%f', 'now') || '000'",
                default => self::NOW,
            }.')';
        }

        return 1 === preg_match("/^([+-]?[\d.]+|'(?:[^']|'')*'|true|false|null)$/i", $default) ? $default : "($default)";
    }

    /** An expression as the database gives it: without parentheses around it. */
    private static function unwrap(string $expression): string
    {
        $expression = 1 === preg_match('/^\((.*)\)$/s', $expression, $m) ? $m[1] : $expression;

        return 1 === preg_match('/^(true|false|null)$/i', $expression) ? strtolower($expression) : $expression;
    }

    /** @return array<string, string> the statements creating the indexes that are not constraints, by name */
    private static function indexes(Table $table): array
    {
        $indexes = [];
        foreach ($table->indexes as $index) {
            if (!$index['unique']) {
                $name = self::name($table, $index['columns']);
                $indexes[$name] = \sprintf('CREATE INDEX "%s" ON "%s" (%s);', $name, $table->name, self::columns($index['columns']));
            }
        }
        foreach ($table->customIndexes as $name => ['sql' => $sql]) {
            if (1 === preg_match('/^CREATE (?:UNIQUE )?INDEX "[^"]+" ON "[^"]+" USING (\w+)/', $sql, $m)) {
                throw new MappingException("An index of the table \"{$table->name}\" uses {$m[1]}: it needs PostgreSQL");
            }
            $indexes[$name] = $sql;
        }

        return $indexes;
    }

    /** @param list<string> $columns */
    private static function name(Table $table, array $columns): string
    {
        return $table->name.'_'.implode('_', $columns).'_idx';
    }

    /** @param array{table: string, columns: non-empty-array<string, string>, cascade: bool} $key */
    private static function foreignKey(array $key): string
    {
        return 'FOREIGN KEY ('.self::columns(array_keys($key['columns'])).')'.self::references($key);
    }

    /** @param array{table: string, columns: non-empty-array<string, string>, cascade: bool} $key */
    private static function references(array $key): string
    {
        return \sprintf(' REFERENCES "%s" (%s)%s', $key['table'], self::columns(array_values($key['columns'])), $key['cascade'] ? ' ON DELETE CASCADE' : '');
    }

    /** @param list<string> $columns */
    private static function columns(array $columns): string
    {
        return '"'.implode('", "', $columns).'"';
    }
}
