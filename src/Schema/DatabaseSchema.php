<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Database;
use Eyrie\Mapping\Converter;

/**
 * The tables of a PostgreSQL database, read from its catalog.
 *
 * @internal
 */
final readonly class DatabaseSchema
{
    private const string TABLES = "c.relkind IN ('r', 'p') AND pg_table_is_visible(c.oid) AND c.relname = ANY(?)";

    public function __construct(private Database $db)
    {
    }

    /**
     * Every table of the application, without the ones of the extensions and the partitions of another table.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND pg_table_is_visible(c.oid) AND n.nspname NOT IN ('pg_catalog', 'information_schema')
            AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
            ORDER BY c.relname", []);

        return array_map(static fn (array $row) => (string) $row[0], $rows);
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, Table> the ones that exist, by name
     */
    public function tables(array $names): array
    {
        $tables = [];
        foreach ($this->read(
            'SELECT c.relname, a.attname, format_type(a.atttypid, a.atttypmod), a.attnotnull, pg_get_expr(d.adbin, d.adrelid), a.attidentity, a.attgenerated, col_description(c.oid, a.attnum), obj_description(c.oid, \'pg_class\')
            FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
            LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
            WHERE '.self::TABLES.' ORDER BY c.relname, a.attnum', $names) as [$table, $column, $type, $notNull, $default, $identity, $generated, $comment, $about]) {
            $tables[$table] ??= new Table($table);
            $tables[$table]->comment = $about;
            $tables[$table]->columns[$column] = new Column($column, $type, '' === $notNull, '' === $default || '' !== $generated ? null : $default, '' !== $identity, generated: '' === $generated ? null : $default, comment: $comment);
        }
        foreach ($this->read(
            "SELECT c.relname, x.relname, EXISTS (SELECT 1 FROM pg_constraint k WHERE k.conindid = i.indexrelid AND k.contype = 'u'), i.indpred IS NOT NULL OR i.indexprs IS NOT NULL OR m.amname <> 'btree', i.indisprimary, i.indisunique, array_to_string(ARRAY(
                SELECT a.attname FROM unnest(i.indkey) WITH ORDINALITY AS k (attnum, position)
                JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.attnum
                WHERE k.position <= i.indnkeyatts ORDER BY k.position
            ), E'\\n')
            FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid JOIN pg_class x ON x.oid = i.indexrelid JOIN pg_am m ON m.oid = x.relam
            WHERE i.indisvalid AND ".self::TABLES.' ORDER BY i.indexrelid', $names) as [$table, $name, $constraint, $custom, $primary, $unique, $columns]) {
            $columns = explode("\n", $columns);
            if ('' !== $primary) {
                $tables[$table]->primaryKey = $columns;
                $tables[$table]->primaryKeyName = $name;
                continue;
            }
            $tables[$table]->existing[$name] = ['columns' => $columns, 'unique' => '' !== $unique, 'constraint' => '' !== $constraint, 'custom' => '' !== $custom];
            if ('' === $custom) {
                $tables[$table]->indexes[] = ['columns' => $columns, 'unique' => '' !== $unique];
            }
        }
        foreach ($this->read(
            "SELECT c.relname, t.relname, k.confdeltype,
                array_to_string(ARRAY(SELECT a.attname FROM unnest(k.conkey) WITH ORDINALITY AS x (attnum, position) JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = x.attnum ORDER BY x.position), E'\\n'),
                array_to_string(ARRAY(SELECT b.attname FROM unnest(k.confkey) WITH ORDINALITY AS x (attnum, position) JOIN pg_attribute b ON b.attrelid = t.oid AND b.attnum = x.attnum ORDER BY x.position), E'\\n')
            FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_class t ON t.oid = k.confrelid
            WHERE k.contype = 'f' AND ".self::TABLES, $names) as [$table, $target, $onDelete, $columns, $targets]) {
            $tables[$table]->foreignKeys[] = ['table' => $target, 'columns' => array_combine(explode("\n", $columns), explode("\n", $targets)), 'cascade' => 'c' === $onDelete];
        }

        foreach ($this->read("SELECT c.relname, k.conname FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid WHERE k.contype = 'c' AND ".self::TABLES, $names) as [$table, $name]) {
            $tables[$table]->checks[$name] = '';
        }

        return $tables;
    }

    /** The default value or the computation of a column of a type, as PostgreSQL writes it: to compare it with the one it has. */
    public function expression(string $table, Column $column, string $type): string
    {
        $expression = '';
        try {
            $this->db->transaction(static function (Database $db) use ($table, $column, $type, &$expression): void {
                $definition = null === $column->generated ? "DEFAULT {$column->default}" : "GENERATED ALWAYS AS ({$column->generated}) STORED";
                $db->pdo->exec(\sprintf('CREATE TEMP TABLE eyrie_expression (LIKE "%s"); ALTER TABLE eyrie_expression ADD COLUMN eyrie_column %s %s', $table, $type, $definition));
                $expression = (string) $db->fetchAll("SELECT pg_get_expr(d.adbin, d.adrelid) FROM pg_attrdef d JOIN pg_attribute a ON a.attrelid = d.adrelid AND a.attnum = d.adnum WHERE a.attrelid = 'eyrie_expression'::regclass AND a.attname = 'eyrie_column'", [])[0][0];
                throw new Rollback();
            });
        } catch (Rollback) {
        }

        return $expression;
    }

    /**
     * @param list<string> $names
     *
     * @return iterable<array<int, string>> null and false are empty strings
     */
    private function read(string $sql, array $names): iterable
    {
        foreach ($this->db->iterate($sql, [Converter::toArray($names)]) as $row) {
            yield array_map(strval(...), $row);
        }
    }
}
