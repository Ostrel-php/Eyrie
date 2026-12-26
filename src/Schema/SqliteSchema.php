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
 * column refuses the values of another type. SQLite changes most columns by creating the table again: see rebuild().
 *
 * A table of the database is read with its statement, the ones of its indexes and triggers (objects), its foreign keys
 * and its unique constraints.
 *
 * @phpstan-type Source array{table: Table, sql: string, objects: list<string>, keys: list<array{table: string, columns: non-empty-array<string, string>, sql: string}>, uniques: list<list<string>>}
 *
 * @internal
 */
final readonly class SqliteSchema
{
    /** A migration with this line runs without foreign keys, which are checked at its end: a table can be dropped without the rows that refer to it. */
    public const string WITHOUT_KEYS = '-- eyrie: foreign-keys-off';

    /** Start of the name of a table that replaces another one. */
    private const string NEW = 'eyrie_new_';
    /** The current time, as Sqlite::date() writes it. */
    private const string NOW = "strftime('%Y-%m-%d %H:%M:%f', 'now') || '000+00:00'";
    /** gen_random_uuid() of PostgreSQL. */
    private const string UUID = "lower(hex(randomblob(4)) || '-' || hex(randomblob(2)) || '-4' || substr(hex(randomblob(2)), 2) || '-' || substr('89AB', 1 + (random() & 3), 1) || substr(hex(randomblob(2)), 2) || '-' || hex(randomblob(6)))";
    /** What a table can have, and that its columns do not tell. */
    private const string UNKNOWN = '/\b(CHECK|COLLATE|DEFERRABLE|ON\s+CONFLICT|WITHOUT\s+ROWID|VIRTUAL)\b/i';

    /** A check that Eyrie wrote, on its own line: the end of its name is a hash. */
    private const string CHECK = '/^\s*CONSTRAINT "(\w+_[0-9a-f]{8})" CHECK \(.*\),?$/m';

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

        self::numberKeys($table);

        return [self::definition($table, $table->name, array_map(self::foreignKey(...), $table->foreignKeys)), ...array_values(self::indexes($table))];
    }

    /** A key that a sequence numbers is numbered by the database itself, when it has no sequence. */
    public static function numberKeys(Table $table, string $database = 'SQLite'): void
    {
        foreach ($table->columns as $name => $column) {
            if (1 === preg_match('/^nextval\(/i', $column->default ?? '')) {
                $table->columns[$name] = [$name] === $table->primaryKey
                    ? new Column($name, $column->type, false, null, true)
                    : throw new MappingException("The column \"$name\" of \"{$table->name}\" has a sequence: it needs PostgreSQL");
            }
        }
    }

    /** @param list<string> $constraints */
    private static function definition(Table $table, string $name, array $constraints): string
    {
        $lines = array_map(static fn (Column $column) => self::column($table, $column), array_values($table->columns));
        if (1 < \count($table->primaryKey)) {
            $lines[] = 'PRIMARY KEY ('.self::columns($table->primaryKey).')';
        }

        $checks = array_map(SchemaDiff::check(...), array_keys($table->checks), $table->checks);

        return \sprintf("CREATE TABLE \"%s\" (\n    %s\n) STRICT;", $name, implode(",\n    ", [...$lines, ...$constraints, ...$checks]));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (array $row) => (string) $row[0], $this->db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name", []));
    }

    /**
     * What the database lacks for the entities to work, then what no entity uses any more, as comments.
     *
     * @param array<string, Table>           $expected
     * @param list<string>                   $names    the tables that may exist
     * @param list<string>                   $created  the ones known to be created by Eyrie
     * @param \Closure(string, string): bool $ignored  whether a column of a table is left alone
     *
     * @return array{required: list<string>, leftovers: list<string>, tables: list<string>}
     */
    public function compare(array $expected, array $names, array $created, History $history, \Closure $ignored): array
    {
        $required = $actual = [];
        foreach ($names as $name) {
            $source = $this->read($name);
            if ([] === $source['table']->columns) {
                continue;
            }
            $actual[$name] = self::typed($source['table']);
            foreach (array_keys($actual[$name]->columns) as $column) {
                if ($ignored($name, $column)) {
                    unset($actual[$name]->columns[$column]); // its indexes are kept: they may serve another column
                }
            }
            if (isset($expected[$name])) {
                array_walk($expected[$name]->columns, static fn (Column $column) => $ignored($name, $column->name) && $expected[$name]->forget($column->name));
                self::numberKeys($expected[$name]);
                array_push($required, ...self::alter($source, $expected[$name], $history));
            }
        }
        foreach (array_diff_key($expected, $actual) as $table) {
            array_push($required, ...self::create($table));
        }
        // written for PostgreSQL, the comments on what is left have the same SQL on SQLite
        $diff = new SchemaDiff($actual, array_map(self::typed(...), $expected), $created, $history);

        return ['required' => $required, 'leftovers' => $diff->leftovers(), 'tables' => $diff->removedTables()];
    }

    /**
     * @param Source $source
     *
     * @return list<string>
     */
    private static function alter(array $source, Table $table, History $history): array
    {
        $actual = $source['table'];
        $statements = $changed = $notes = [];
        $loses = false;
        foreach ($table->columns as $column) {
            $current = $actual->columns[$column->name] ?? null;
            if (null === $current) {
                $key = array_find($table->foreignKeys, static fn (array $key) => \array_key_exists($column->name, $key['columns']));
                if (self::canBeAdded($column, $key)) {
                    $statements[] = \sprintf('ALTER TABLE "%s" ADD COLUMN %s%s;', $table->name, self::column($table, $column), null === $key ? '' : self::references($key));
                    continue;
                }
                $changed[] = $column->name;
                if (!$column->nullable && null === $column->default && null === $column->generated) {
                    $notes[] = \sprintf('-- Fails if "%s" has rows: give a DEFAULT to "%s", or let it be null and fill it first.', $table->name, $column->name);
                }
                continue;
            }
            $computed = $column->generated !== $current->generated && '?' !== $current->generated;
            if ($computed || !self::accepts($column, $current->type) || $column->nullable !== $current->nullable || (null !== $column->default && self::value(self::default($column)) !== self::value((string) $current->default))) {
                $changed[] = $column->name;
            }
            if (!$column->nullable && $current->nullable) {
                $notes[] = \sprintf('-- Fails if a row has no value: UPDATE "%s" first, to fill "%s".', $table->name, $column->name);
            }
            if ($computed && null === $current->generated) {
                $notes[] = \sprintf('-- "%s" becomes a computed column: this loses its current values.', $column->name);
                $loses = true;
            }
        }
        if ([] !== array_diff($table->primaryKey, $actual->primaryKey) || [] !== array_diff($actual->primaryKey, $table->primaryKey)) { // in another order, it is the same key
            $changed = [...$changed, ...$table->primaryKey];
        }
        foreach ($table->foreignKeys as $key) {
            $isNew = [] !== array_diff_key($key['columns'], $actual->columns);
            if (!array_any($source['keys'], static fn (array $current) => $current['table'] === $key['table'] && $current['columns'] == $key['columns']) && (!$isNew || 1 < \count($key['columns']))) {
                $changed = [...$changed, ...array_keys($key['columns'])];
            }
        }
        $dropped = array_values(array_filter(array_keys($actual->checksWithout($table)), $history->named(...)));
        $checked = [] !== $dropped || [] !== $table->checksWithout($actual);
        if ([] !== $table->checksWithout($actual)) {
            $notes[] = \sprintf('-- Fails if a row of "%s" breaks a check.', $table->name);
        }
        if ([] !== $changed || $checked) {
            // Doctrine writes NOT DEFERRABLE, which changes nothing
            $sql = (string) preg_replace([self::CHECK, "/'(?:[^']|'')*'/", '/\bNOT\s+DEFERRABLE\b/i'], ['', "''", ''], $source['sql']);
            if (1 === preg_match(self::UNKNOWN, $sql, $m)) {
                $notes[] = \sprintf('-- The definition of "%s" has %s, which Eyrie does not write: add it below, or it is lost.', $table->name, strtoupper((string) preg_replace('/\s+/', ' ', $m[1])));
                $loses = true;
            }
            $rebuild = self::rebuild($source, $table, $history, $dropped);
            $what = [...array_map(static fn (string $column) => "\"$column\"", array_unique($changed)), ...$checked ? ["the checks of \"{$table->name}\""] : []];
            $statements = [implode("\n", [
                '-- SQLite changes '.implode(', ', $what).' by creating the table again, with its rows.',
                ...$notes,
                $loses ? '-- '.str_replace("\n", "\n-- ", $rebuild) : $rebuild,
            ])];
        }
        foreach (self::indexes($table) as $name => $sql) {
            $columns = array_find($table->indexes, static fn (array $index) => self::name($table, $index) === $name);
            if (null === $columns ? !$actual->hasCustomIndex($name) : !$actual->hasIndex($columns['columns'], $columns['unique'])) {
                $statements[] = $sql;
            }
        }

        return $statements;
    }

    /**
     * ALTER TABLE only adds a column whose value in the existing rows is known.
     *
     * @param array{columns: non-empty-array<string, string>, ...}|null $key its foreign key
     */
    private static function canBeAdded(Column $column, ?array $key): bool
    {
        return null === $column->generated && match (true) {
            null !== $key => $column->nullable && null === $column->default && 1 === \count($key['columns']),
            null === $column->default => $column->nullable,
            default => !str_starts_with(self::default($column), '('),
        };
    }

    /**
     * The table is created under another name, receives the rows, and takes the place of the previous one. The columns,
     * constraints, indexes and triggers that the entity does not know are kept.
     *
     * @param Source       $source
     * @param list<string> $dropped names of the checks to leave out
     */
    private static function rebuild(array $source, Table $table, History $history, array $dropped): string
    {
        $actual = $source['table'];
        $new = new Table($table->name);
        $new->primaryKey = $table->primaryKey;
        // one that no migration created is kept, as the columns are
        $new->checks = array_diff_key($actual->checks, array_flip($dropped)) + $table->checksWithout($actual);
        $values = [];
        foreach ($actual->columns + $table->columns as $name => $current) {
            $column = $table->columns[$name] ?? null;
            $kept = isset($actual->columns[$name]);
            $new->columns[$name] = match (true) {
                null === $column => new Column($name, self::strict($current->type), $current->nullable, $current->default, generated: $current->generated),
                // as on PostgreSQL, a default value that comes from elsewhere is kept
                null === $column->default && $kept && !$history->gaveDefault($table->name, $name) && null === $column->generated && !$column->identity => new Column($name, $column->type, $column->nullable, $current->default),
                default => $column,
            };
            if ($kept && null === $new->columns[$name]->generated) {
                $values[$name] = null !== $column && self::isDate($column) && 'TEXT' !== $current->type
                    ? \sprintf('eyrie_date("%s"%s)', $name, 'timestamp with time zone' === ColumnType::base($column->type) ? '' : ", '".ColumnType::base($column->type)."'")
                    : "\"$name\"";
            }
        }
        $keys = array_filter($source['keys'], static fn (array $key) => !array_any($table->foreignKeys, static fn (array $expected) => array_keys($expected['columns']) == array_keys($key['columns']) && $expected['table'] !== $key['table']));
        $constraints = [
            ...array_map(static fn (array $columns) => 'UNIQUE ('.self::columns($columns).')', $source['uniques']),
            ...array_column($keys, 'sql'),
            ...array_map(self::foreignKey(...), array_filter($table->foreignKeys, static fn (array $key) => !array_any($keys, static fn (array $current) => $current['table'] === $key['table'] && $current['columns'] == $key['columns']))),
        ];
        $temporary = self::NEW.$table->name;

        return implode("\n", [
            self::definition($new, $temporary, $constraints),
            \sprintf('INSERT INTO "%s" (%s) SELECT %s FROM "%s";', $temporary, self::columns(array_keys($values)), implode(', ', $values), $table->name),
            // the key of a deleted row must not be given again
            ...1 === preg_match('/\bAUTOINCREMENT\b/i', $source['sql']) && array_any($new->columns, static fn (Column $column) => $column->identity) ? [
                "DELETE FROM sqlite_sequence WHERE name = '$temporary';",
                "INSERT INTO sqlite_sequence (name, seq) SELECT '$temporary', seq FROM sqlite_sequence WHERE name = '{$table->name}';",
            ] : [],
            "DROP TABLE \"{$table->name}\";",
            "ALTER TABLE \"$temporary\" RENAME TO \"{$table->name}\";",
            ...array_map(static fn (string $sql) => rtrim($sql, "; \n").';', $source['objects']),
        ]);
    }

    /** Whether a column already has the values of a type: the tables of other tools have names such as VARCHAR(50). */
    private static function accepts(Column $column, string $declared): bool
    {
        $type = self::type($column->type);

        return $type === $declared || match ($type) {
            'INTEGER' => 1 === preg_match('/INT|BOOL/i', $declared),
            'REAL' => 1 === preg_match('/REAL|FLOA|DOUB|NUMERIC|DECIMAL/i', $declared),
            // a date written by another tool has another format
            'TEXT' => !self::isDate($column) && 1 === preg_match('/CHAR|CLOB|TEXT/i', $declared),
            default => false,
        };
    }

    private static function isDate(Column $column): bool
    {
        return 1 === preg_match('/^(timestamp|date|time)\b/', $column->type);
    }

    /** The type of a STRICT table for a declared one. */
    private static function strict(string $declared): string
    {
        return match (true) {
            1 === preg_match('/INT|BOOL/i', $declared) => 'INTEGER',
            1 === preg_match('/CHAR|CLOB|TEXT/i', $declared) => 'TEXT',
            '' === $declared, 1 === preg_match('/BLOB/i', $declared) => 'BLOB',
            1 === preg_match('/REAL|FLOA|DOUB/i', $declared) => 'REAL',
            default => 'ANY',
        };
    }

    /** A table with the types of SQLite, so that two tables can be compared. */
    private static function typed(Table $table): Table
    {
        $typed = clone $table;
        $typed->columns = array_map(static fn (Column $column) => new Column($column->name, \in_array(self::strict($column->type), ['ANY', 'BLOB'], true) ? self::type($column->type) : self::strict($column->type), $column->nullable, null, generated: $column->generated), $table->columns);

        return $typed;
    }

    /**
     * A table of the database, without column when it does not exist.
     *
     * @return Source
     */
    private function read(string $name): array
    {
        $table = new Table($name);
        $sql = $this->rows("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", $name)[0][0] ?? '';
        $primary = $uniques = $keys = [];
        foreach ($this->rows('SELECT name, type, "notnull", dflt_value, pk, hidden FROM pragma_table_xinfo(?) ORDER BY cid', $name) as [$column, $type, $notNull, $default, $key, $hidden]) {
            // the expression is only known when the column has its own line, as Eyrie writes it
            $generated = 1 === preg_match('/^\s*"?'.preg_quote($column, '/').'"? .*GENERATED ALWAYS AS \((.*)\) STORED,?$/m', $sql, $m) ? $m[1] : '?';
            $table->columns[$column] = new Column($column, $type, '1' !== $notNull && '0' === $key, \in_array(strtoupper($default), ['', 'NULL'], true) ? null : $default, generated: '0' === $hidden ? null : $generated);
            if ('0' !== $key) {
                $primary[(int) $key] = $column;
            }
        }
        ksort($primary);
        $table->primaryKey = array_values($primary);
        preg_match_all('/^\s*CONSTRAINT "(\w+_[0-9a-f]{8})" CHECK \((.*)\),?$/m', $sql, $m);
        $table->checks = array_combine($m[1], $m[2]);
        foreach ($this->rows('SELECT name, "unique", partial, origin FROM pragma_index_list(?)', $name) as [$index, $unique, $partial, $origin]) {
            $columns = array_column($this->rows('SELECT name FROM pragma_index_info(?) ORDER BY seqno', $index), 0);
            $custom = '1' === $partial || \in_array('', $columns, true); // an expression has no name
            if ('c' === $origin) {
                $table->existing[$index] = ['columns' => $columns, 'unique' => '1' === $unique, 'constraint' => false, 'custom' => $custom];
            } elseif ('u' === $origin) {
                $uniques[] = $columns;
            }
            if (!$custom) {
                $table->indexes[] = ['columns' => $columns, 'unique' => '1' === $unique];
            }
        }
        foreach ($this->rows('SELECT id, "table", "from", coalesce("to", \'\'), on_update, on_delete FROM pragma_foreign_key_list(?) ORDER BY id DESC, seq', $name) as [$id, $target, $from, $to, $onUpdate, $onDelete]) {
            $keys[$id] = [
                'table' => $target,
                'columns' => [...$keys[$id]['columns'] ?? [], $from => '' === $to ? ($this->read($target)['table']->primaryKey[0] ?? '') : $to],
                'actions' => ('NO ACTION' === $onUpdate ? '' : " ON UPDATE $onUpdate").('NO ACTION' === $onDelete ? '' : " ON DELETE $onDelete"),
            ];
        }

        return [
            'table' => $table,
            'sql' => $sql,
            'objects' => array_column($this->rows("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY rowid", $name), 0),
            'keys' => array_values(array_map(static fn (array $key) => ['table' => $key['table'], 'columns' => $key['columns'], 'sql' => self::foreignKey(['cascade' => false] + $key).$key['actions']], $keys)),
            'uniques' => $uniques,
        ];
    }

    /** @return list<array<int, string>> null is an empty string */
    private function rows(string $sql, string $name): array
    {
        return array_map(static fn (array $row) => array_map(strval(...), $row), $this->db->fetchAll($sql, [$name]));
    }

    private static function column(Table $table, Column $column): string
    {
        if ($column->identity) {
            return "\"{$column->name}\" INTEGER PRIMARY KEY AUTOINCREMENT"; // without it, the key of the last deleted row is given again
        }

        return \sprintf('"%s" %s', $column->name, self::type($column->type))
            .($column->nullable ? '' : ' NOT NULL')
            .([$column->name] === $table->primaryKey ? ' PRIMARY KEY' : '')
            .(null === $column->default ? '' : ' DEFAULT '.self::default($column))
            .(null === $column->generated ? '' : " GENERATED ALWAYS AS ({$column->generated}) STORED");
    }

    /** The type that stores the values of a PostgreSQL type, or of a SQLite one. */
    private static function type(string $type): string
    {
        return match (strtolower(ColumnType::base($type))) {
            'bigint', 'integer', 'smallint', 'boolean' => 'INTEGER',
            'double precision', 'real', 'numeric' => 'REAL',
            'bytea', 'blob' => 'BLOB',
            'any' => 'ANY',
            default => 'TEXT',
        };
    }

    /** A default value: an expression is between parentheses. */
    private static function default(Column $column): string
    {
        $default = (string) $column->default;
        if (\in_array(strtolower($default), ['now()', 'current_timestamp'], true)) {
            return '('.match (ColumnType::base($column->type)) {
                'date' => "date('now')",
                'timestamp without time zone' => "strftime('%Y-%m-%d %H:%M:%f', 'now') || '000'",
                default => self::NOW,
            }.')';
        }

        if ('gen_random_uuid()' === strtolower($default)) {
            return '('.self::UUID.')';
        }

        return 1 === preg_match("/^([+-]?[\d.]+|'(?:[^']|'')*'|true|false|null)$/i", $default) ? $default : "($default)";
    }

    /** A default value as it is compared: the database gives it without its parentheses, and has no boolean. */
    private static function value(string $default): string
    {
        $default = 1 === preg_match('/^\((.*)\)$/s', $default, $m) ? $m[1] : $default;

        return match (strtolower($default)) {
            'true' => '1',
            'false' => '0',
            default => $default,
        };
    }

    /** @return array<string, string> the statements creating the indexes, by name */
    private static function indexes(Table $table): array
    {
        $indexes = [];
        foreach ($table->indexes as $index) {
            $name = self::name($table, $index);
            $indexes[$name] = \sprintf('CREATE %sINDEX "%s" ON "%s" (%s);', $index['unique'] ? 'UNIQUE ' : '', $name, $table->name, self::columns($index['columns']));
        }
        foreach ($table->customIndexes as $name => ['sql' => $sql]) {
            if (1 === preg_match('/^CREATE (?:UNIQUE )?INDEX "[^"]+" ON "[^"]+" USING (\w+)/', $sql, $m)) {
                throw new MappingException("An index of the table \"{$table->name}\" uses {$m[1]}: it needs PostgreSQL");
            }
            $indexes[$name] = $sql;
        }

        return $indexes;
    }

    /** @param array{columns: list<string>, unique: bool} $index */
    private static function name(Table $table, array $index): string
    {
        return $table->name.'_'.implode('_', $index['columns']).($index['unique'] ? '_key' : '_idx');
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
