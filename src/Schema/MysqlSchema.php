<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Sql\Mariadb;
use Eyrie\Sql\Mysql;

/**
 * The tables of the entities on MySQL or MariaDB: created, or compared with the ones of a database. The database writes the
 * expected columns itself, in a temporary table: both tables are then described in the same way, with their default values as SQL.
 *
 * @phpstan-type Definition array{type: string, collation: ?string, nullable: bool, default: ?string, extra: string, comment: string, generated: ?string, check: ?string}
 * @phpstan-type ForeignKey array{table: string, columns: non-empty-array<string, string>, cascade: bool}
 *
 * @internal
 */
final readonly class MysqlSchema
{
    private const string TEMPORARY = 'eyrie_expected';
    /** The longest name of an index. */
    private const int NAME = 64;

    private Mysql $dialect;

    public function __construct(private Database $db)
    {
        $this->dialect = $db->dialect instanceof Mysql ? $db->dialect : throw new LogicException('The connection is not the one of MySQL or MariaDB');
    }

    private function options(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE '.$this->dialect->collation();
    }

    /**
     * The tables, their indexes, then their foreign keys: a table can refer to one that is created later.
     *
     * @param iterable<Table>                                        $tables
     * @param array<string, array{type: string, collation: ?string}> $existing the columns of the database that a foreign key can refer to, by `table.column`: both have the same type
     *
     * @return list<string>
     */
    public function create(iterable $tables, array $existing = []): array
    {
        $statements = $keys = [];
        foreach ($tables as $table) {
            SqliteSchema::numberKeys($table, $this->dialect->name());
            $lines = array_map(fn (Column $column) => $this->column($table, $column, $existing), array_values($table->columns));
            $lines[] = 'PRIMARY KEY ('.self::columns($table->primaryKey).')';
            foreach ($table->checks as $name => $expression) {
                $lines[] = self::check($name, $expression);
            }
            $statements[] = \sprintf("CREATE TABLE `%s` (\n    %s\n) %s;", $table->name, implode(",\n    ", $lines), $this->options().(null === $table->comment ? '' : ' COMMENT='.self::text($table->comment)));
            array_push($statements, ...array_values($this->indexes($table)));
            array_push($keys, ...array_map(static fn (array $key) => self::foreignKey($table->name, $key), $table->foreignKeys));
        }

        return [...$statements, ...$keys];
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (array $row) => (string) $row[0], $this->db->fetchAll("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", []));
    }

    /**
     * What the database lacks for the entities to work, then what no entity uses any more, as comments.
     *
     * @param array<string, Table>           $expected
     * @param list<string>                   $names    the tables that may exist
     * @param list<string>                   $created  the ones known to be created by Eyrie
     * @param \Closure(string, string): bool $ignored  whether a column of a table is left alone
     *
     * @return array{required: list<string>, comments: list<string>, leftovers: list<string>, tables: list<string>}
     */
    public function compare(array $expected, array $names, array $created, History $history, \Closure $ignored): array
    {
        $actual = $definitions = $types = $required = $keys = $comments = [];
        $existing = array_flip($this->names());
        foreach (array_filter($names, static fn (string $name) => isset($existing[$name])) as $name) {
            $definitions[$name] = $this->definitions($name);
            $actual[$name] = $this->read($name, $definitions[$name]);
        }
        foreach ($expected as $name => $table) {
            foreach (array_keys($table->columns) as $column) {
                if ($ignored($name, $column)) {
                    $table->forget($column);
                }
            }
            SqliteSchema::numberKeys($table, $this->dialect->name());
            foreach (array_intersect_key($table->columns, $definitions[$name] ?? []) as $column => $definition) {
                if ($this->accepts($table, $definition, $definitions[$name][$column]['type'])) {
                    // its collation is the one that it is about to have
                    $types["$name.$column"] = ['type' => $definitions[$name][$column]['type'], 'collation' => $this->type($table, $definition)[1]];
                }
            }
        }
        foreach (array_intersect_key($expected, $actual) as $name => $table) {
            $this->alter($table, $actual[$name], $definitions[$name], $types, $history, $required, $keys, $comments);
        }
        $new = $this->create(array_diff_key($expected, $actual), $types);
        foreach ($actual as $name => $table) {
            foreach (array_keys($table->columns) as $column) {
                if ($ignored($name, $column)) {
                    unset($table->columns[$column]);
                }
            }
        }
        $diff = new SchemaDiff(array_map($this->typed(...), $actual), array_map($this->typed(...), $expected), $created, $history);

        return [
            'required' => [...$required, ...$new, ...$keys],
            'comments' => $comments,
            'leftovers' => array_map(self::quote(...), $diff->leftovers()),
            'tables' => array_map(self::quote(...), $diff->removedTables()),
        ];
    }

    /** The SQL of the standard in comments, with the quotes of MySQL. */
    private static function quote(string $sql): string
    {
        $sql = (string) preg_replace('/ of "([^"]+)"\.\n-- Removed\? DROP INDEX "([^"]+)";/', " of \"$1\".\n-- Removed? DROP INDEX \"$2\" ON \"$1\";", $sql);

        return str_replace('"', '`', $sql);
    }

    /**
     * @param array<string, Definition>                              $actual     the columns of the database
     * @param array<string, array{type: string, collation: ?string}> $types      see create()
     * @param list<string>                                           $statements
     * @param list<string>                                           $keys       statements of the foreign keys, run after the new tables
     * @param list<string>                                           $comments   statements that only change a comment
     */
    private function alter(Table $table, Table $current, array $actual, array $types, History $history, array &$statements, array &$keys, array &$comments): void
    {
        $expected = $this->expected($table, $types);
        // as on PostgreSQL: see SchemaDiff
        foreach (array_keys($current->checksWithout($table)) as $name) {
            if ($history->named($name)) {
                $statements[] = \sprintf('ALTER TABLE `%s` DROP CONSTRAINT `%s`;', $table->name, $name);
            }
        }
        foreach ($table->columns as $name => $column) {
            $sql = $this->column($table, $column, $types, true);
            if (!isset($actual[$name])) {
                $note = !$column->nullable && null === $column->default && !$column->identity && null === $column->generated
                    ? "-- {$this->dialect->name()} writes an empty value in the rows of `{$table->name}`: give them one with a DEFAULT, or let it be null, then UPDATE and change it.\n"
                    : '';
                $statements[] = \sprintf('%sALTER TABLE `%s` ADD COLUMN %s;', $note, $table->name, $sql);
                continue;
            }
            $this->change($table, $current, $column, $expected[$name], $actual[$name], $statements, $comments);
        }
        if (null !== $table->comment && $table->comment !== $current->comment) {
            $comments[] = \sprintf('ALTER TABLE `%s` COMMENT=%s;', $table->name, self::text($table->comment));
        }
        foreach ($table->checksWithout($current) as $name => $expression) {
            $statements[] = \sprintf("-- Fails if a row of `%s` breaks it.\nALTER TABLE `%1\$s` ADD %s;", $table->name, self::check($name, $expression));
        }
        if ([] === $current->primaryKey) {
            $statements[] = \sprintf('ALTER TABLE `%s` ADD PRIMARY KEY (%s);', $table->name, self::columns($table->primaryKey));
        } elseif ([] !== array_diff($current->primaryKey, $table->primaryKey) || [] !== array_diff($table->primaryKey, $current->primaryKey)) { // in another order, it is the same key
            $statements[] = \sprintf("-- The primary key of `%s` was (%s): drop the foreign keys that refer to it first.\n-- ALTER TABLE `%1\$s` DROP PRIMARY KEY, ADD PRIMARY KEY (%s);", $table->name, self::columns($current->primaryKey), self::columns($table->primaryKey));
        }
        foreach ($this->indexes($table) as $name => $sql) {
            $index = array_find($table->indexes, static fn (array $index) => self::name($table, $index) === $name);
            if (null === $index ? !$current->hasCustomIndex($name) : !$current->hasIndex($index['columns'], $index['unique'])) {
                $statements[] = $sql;
            }
        }
        foreach ($table->foreignKeys as $key) {
            if (!array_any($current->foreignKeys, static fn (array $other) => $other['table'] === $key['table'] && $other['columns'] == $key['columns'])) { // in another order, it is the same key
                $keys[] = self::foreignKey($table->name, $key);
            }
        }
    }

    /**
     * @param Definition   $expected
     * @param Definition   $actual
     * @param list<string> $statements
     * @param list<string> $comments
     */
    private function change(Table $table, Table $current, Column $column, array $expected, array $actual, array &$statements, array &$comments): void
    {
        $accepted = $this->accepts($table, $column, $actual['type']);
        $isComputed = $expected['generated'] !== $actual['generated'];
        if ($accepted && $expected['nullable'] === $actual['nullable'] && !$isComputed
            && (null === $expected['collation'] || null === $actual['collation'] || $expected['collation'] === $actual['collation'])
            && (null === $column->default || $expected['default'] === $actual['default'])
            && (!$column->identity || str_contains($actual['extra'], 'auto_increment'))) {
            if (null === $column->comment || $column->comment === $actual['comment']) {
                return;
            }
            $statements = &$comments; // the same definition, with its new comment
        }
        $name = "`{$column->name}`";
        $alter = "ALTER TABLE `{$table->name}` ";
        if ($isComputed) {
            $changes = [$alter."DROP COLUMN $name, ADD COLUMN ".$this->column($table, $column, [], true).';'];
            foreach ($table->checksOn($column->name) as $check => $expression) {
                if (null !== $existing = $current->checkNamed($check)) {
                    array_unshift($changes, $alter."DROP CONSTRAINT `$existing`;");
                    $changes[] = $alter.'ADD '.self::check($check, $expression).';';
                }
            }
            // an index loses the column that is dropped
            foreach ($table->indexes as $index) {
                $existing = array_find_key($current->existing, static fn (array $other) => $other['columns'] === $index['columns'] && $other['unique'] === $index['unique']);
                if (null !== $existing && \in_array($column->name, $index['columns'], true)) {
                    array_unshift($changes, "DROP INDEX `$existing` ON `{$table->name}`;");
                    $changes[] = $this->indexes($table)[self::name($table, $index)];
                }
            }
            // computed again from the other columns: nothing is lost
            null !== $actual['generated'] && null !== $expected['generated']
                ? array_push($statements, ...$changes)
                : $statements[] = "-- `{$table->name}`.$name changes whether it is computed: this loses its current values.\n-- ".implode("\n-- ", $changes);

            return;
        }
        $type = $accepted ? $actual : $expected;
        // what the entity does not tell is kept
        $definition = implode(' ', array_filter([
            $name, self::upper($type['type']),
            null === $expected['collation'] ? null : 'COLLATE '.$expected['collation'],
            null === $expected['generated'] ? null : "GENERATED ALWAYS AS ({$expected['generated']}) ".(str_contains($actual['extra'], 'virtual') ? 'VIRTUAL' : 'STORED'),
            null !== $expected['generated'] && $this->dialect instanceof Mariadb ? null : ($column->nullable ? 'NULL' : 'NOT NULL'), // see column()
            str_contains($actual['extra'], 'invisible') ? 'INVISIBLE' : null,
            null === ($default = null === $column->default ? $actual['default'] : $expected['default']) ? null : 'DEFAULT '.$default,
            1 === preg_match('/on update \S+/i', $actual['extra'], $m) ? strtoupper($m[0]) : null,
            $column->identity || str_contains($actual['extra'], 'auto_increment') ? 'AUTO_INCREMENT' : null,
            '' === ($comment = $column->comment ?? $actual['comment']) ? null : 'COMMENT '.self::text($comment),
            null === $actual['check'] ? null : 'CHECK '.$actual['check'],
        ]));
        $sql = $alter."MODIFY COLUMN $definition;";
        $notes = [];
        if (!$column->nullable && $actual['nullable'] && null === $expected['generated']) {
            $notes[] = "-- Fails if a row has no value: UPDATE `{$table->name}` first.";
        }
        if (!$accepted && self::rounds($actual['type'], $expected['type'])) {
            $notes[] = \sprintf('-- `%s`.%s is a %s: check that its values can be converted.', $table->name, $name, strtoupper($actual['type']));
            $sql = '-- '.$sql;
        }
        $statements[] = implode("\n", [...$notes, $sql]);
    }

    /** Whether a change of type can lose a part of a value without an error: the strict mode refuses the other losses. */
    private static function rounds(string $from, string $to): bool
    {
        $family = static fn (string $type): string => match (true) {
            1 === preg_match('/^(tiny|small|medium|big)?int/', $type) => 'int',
            1 === preg_match('/char|text/', $type) => 'text',
            default => (string) preg_replace('/\(.*/', '', $type),
        };

        return match ($family($from)) {
            'int' => !\in_array($family($to), ['int', 'decimal', 'double', 'text'], true),
            'text' => 'text' !== $family($to),
            'float' => 'double' !== $to,
            'datetime' => !str_starts_with($to, 'datetime') || (int) preg_replace('/\D/', '', $from) > (int) preg_replace('/\D/', '', $to),
            default => true,
        };
    }

    /** Whether a column of the database can hold the values of an entity. */
    private function accepts(Table $table, Column $column, string $actual): bool
    {
        $expected = $this->type($table, $column)[0];
        $accepted = match (true) {
            $expected === $actual => true,
            'uuid' === $actual && 'uuid' === ColumnType::base($column->type) => true, // MariaDB has this type
            'json' === $expected && 'longtext' === $actual => $this->dialect instanceof Mariadb, // without the check that it is valid
            [] === $column->compatible => false, // the type is given by #[Column]
            'bigint' === $expected => '/^((small|medium)?int)( unsigned)?$|^tinyint/',
            'longtext' === $expected, 'varchar(255)' === $expected => '/char|text|^enum/',
            'double' === $expected => '/^(float|decimal)/',
            str_starts_with($expected, 'datetime') => '/^(datetime|timestamp)/',
            default => false,
        };

        return \is_string($accepted) ? 1 === preg_match($accepted, $actual) : $accepted;
    }

    /**
     * The type of a column, and its collation when it is not the one of the tables of Eyrie.
     *
     * @return array{string, ?string}
     */
    private function type(Table $table, Column $column): array
    {
        [$type, $collation] = 1 === preg_match('/^(.*?) collate "?(\w+)"?$/i', $column->type, $m) ? [ColumnType::normalize($m[1]), $m[2]] : [$column->type, null];
        $size = 1 === preg_match('/\(([^)]*)\)/', $type, $m) ? $m[1] : null;
        $sized = static fn (string $name, ?string $default = null): string => $name.(null === ($size ?? $default) ? '' : '('.($size ?? $default).')');
        $indexed = \in_array($column->name, [...$table->primaryKey, ...array_merge(...array_column($table->indexes, 'columns')), ...array_merge(...array_map(static fn (array $key) => array_keys($key['columns']), $table->foreignKeys))], true);

        return [match (ColumnType::base($type)) {
            'boolean' => 'tinyint(1)',
            'integer' => 'int',
            'double precision' => 'double',
            'real' => 'float',
            'numeric' => $sized('decimal', '65,30'),
            'text' => $indexed ? 'varchar(255)' : 'longtext', // an index needs a size
            'character varying' => $sized('varchar', '255'),
            'character' => $sized('char', '1'),
            'uuid' => 'char(36)', // the type UUID of MariaDB refuses the identifiers that do not follow its standard, such as a ULID
            'jsonb' => 'json',
            'timestamp with time zone', 'timestamp without time zone' => $sized('datetime', '6'),
            'time without time zone', 'time with time zone' => $sized('time', '6'),
            'bytea' => 'longblob',
            default => $type,
        }, $collation];
    }

    /**
     * @param array<string, array{type: string, collation: ?string}> $existing see create()
     * @param bool                                                   $alone    added to a table that may have another collation
     */
    private function column(Table $table, Column $column, array $existing, bool $alone = false): string
    {
        [$type, $collation] = $this->type($table, $column);
        $key = array_find($table->foreignKeys, static fn (array $key) => isset($key['columns'][$column->name]));
        $target = null === $key ? null : $existing[$key['table'].'.'.$key['columns'][$column->name]] ?? null;
        if (null !== $target) {
            ['type' => $type, 'collation' => $collation] = $target; // both sides must have the same type
        }
        $isText = 1 === preg_match('/char|text/', $type);
        $collation ??= $alone && $isText ? $this->dialect->collation() : null;

        return "`{$column->name}` ".self::upper($type)
            .(null === $collation || !$isText ? '' : " COLLATE $collation")
            .(null === $column->generated ? '' : " GENERATED ALWAYS AS ({$column->generated}) STORED")
            .(null !== $column->generated && $this->dialect instanceof Mariadb ? '' : ($column->nullable ? ' NULL' : ' NOT NULL')) // MariaDB computes it alone
            .($column->identity ? ' AUTO_INCREMENT' : '')
            .(null === $column->default ? '' : ' DEFAULT '.$this->default($column->default, $type))
            .(null === $column->comment ? '' : ' COMMENT '.self::text($column->comment));
    }

    /** A type as usually written, without a change of the values of an ENUM. */
    private static function upper(string $type): string
    {
        return (string) preg_replace_callback("/'(?:[^']|'')*'|[^']+/", static fn (array $m) => "'" === $m[0][0] ? $m[0] : strtoupper($m[0]), $type);
    }

    private function default(string $default, string $type): string
    {
        if (\in_array(strtolower($default), ['now()', 'current_timestamp'], true)) {
            $precision = 1 === preg_match('/\((\d)\)/', $type, $m) ? "($m[1])" : '';

            return match (true) {
                'date' === $type => '(CURRENT_DATE)',
                str_starts_with($type, 'time(') => "(CURRENT_TIME$precision)",
                default => "CURRENT_TIMESTAMP$precision",
            };
        }
        if ('gen_random_uuid()' === strtolower($default)) {
            return '(UUID())';
        }
        $isLiteral = 1 === preg_match("/^([+-]?[\d.]+|'(?:[^']|'')*'|true|false|null)$/i", $default);

        return $isLiteral && 1 !== preg_match('/text|json|blob/', $type) ? $default : "($default)";
    }

    /** @return array<string, string> the statements creating the indexes, by name */
    private function indexes(Table $table): array
    {
        $indexes = [];
        foreach ($table->indexes as $index) {
            $name = self::name($table, $index);
            $indexes[$name] = \sprintf('CREATE %sINDEX `%s` ON `%s` (%s);', $index['unique'] ? 'UNIQUE ' : '', $name, $table->name, self::columns($index['columns']));
        }
        foreach ($table->customIndexes as $name => ['sql' => $sql]) {
            if (1 !== preg_match('/^CREATE (UNIQUE )?INDEX "[^"]+" ON "[^"]+" (?:USING (\w+) )?\((.*?)\)(?: WHERE (.*))?;$/s', $sql, $m) || '' !== $m[2] || isset($m[4])) {
                throw new MappingException(\sprintf('An index of the table "%s" has the option "%s", which %s does not have', $table->name, '' === ($m[2] ?? '') ? 'where' : 'using', $this->dialect->name()));
            }
            if ($this->dialect instanceof Mariadb) {
                throw new MappingException(\sprintf('MariaDB has no index on an expression, such as "%s" in the table "%s": give the expression to a property, with #[Generated], and index this property', $m[3], $table->name));
            }
            $indexes[$name] = \sprintf('CREATE %sINDEX `%s` ON `%s` (%s);', $m[1], $name, $table->name, implode(', ', array_map(static fn (string $item) => 1 === preg_match('/^\w+$/', $item) ? "`$item`" : "($item)", self::items($m[3]))));
        }

        return $indexes;
    }

    /** @return list<string> the items of a list, where a comma inside parentheses separates nothing */
    private static function items(string $list): array
    {
        preg_match_all("/(?:\((?:[^()]++|(?R))*\)|'(?:[^']|'')*'|[^,()'])+/", $list, $matches);

        return array_map(trim(...), $matches[0]);
    }

    /** @param array{columns: list<string>, unique: bool} $index */
    private static function name(Table $table, array $index): string
    {
        $name = $table->name.'_'.implode('_', $index['columns']).($index['unique'] ? '_key' : '_idx');

        return \strlen($name) <= self::NAME ? $name : substr($name, 0, self::NAME - 9).'_'.substr(hash('sha256', $name), 0, 8);
    }

    /** @param ForeignKey $key */
    private static function foreignKey(string $table, array $key): string
    {
        return \sprintf('ALTER TABLE `%s` ADD FOREIGN KEY (%s) REFERENCES `%s` (%s)%s;', $table, self::columns(array_keys($key['columns'])), $key['table'], self::columns(array_values($key['columns'])), $key['cascade'] ? ' ON DELETE CASCADE' : '');
    }

    /** @param list<string> $columns */
    private static function columns(array $columns): string
    {
        return '`'.implode('`, `', $columns).'`';
    }

    private static function check(string $name, string $expression): string
    {
        return "CONSTRAINT `$name` CHECK ($expression)";
    }

    private static function text(string $text): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $text)."'";
    }

    /**
     * The columns of an entity as the database describes them.
     *
     * @param array<string, array{type: string, collation: ?string}> $types see create()
     *
     * @return array<string, Definition>
     */
    private function expected(Table $table, array $types): array
    {
        $lines = array_map(fn (Column $column) => $this->column($table, $column, $types), array_values($table->columns));
        $lines[] = 'PRIMARY KEY ('.self::columns($table->primaryKey).')';
        $this->db->pdo->exec('DROP TEMPORARY TABLE IF EXISTS `'.self::TEMPORARY.'`');
        $this->db->pdo->exec(\sprintf('CREATE TEMPORARY TABLE `%s` (%s) %s', self::TEMPORARY, implode(', ', $lines), $this->options()));
        try {
            return $this->definitions(self::TEMPORARY);
        } finally {
            $this->db->pdo->exec('DROP TEMPORARY TABLE `'.self::TEMPORARY.'`');
        }
    }

    /** @return array<string, Definition> */
    private function definitions(string $table): array
    {
        // without the character set of the client that wrote a text
        $create = (string) preg_replace("/\b_\w+(?=')/", '', (string) $this->db->fetchAll("SHOW CREATE TABLE `$table`", [])[0][1]);
        $definitions = [];
        foreach ($this->db->fetchAll("SHOW FULL COLUMNS FROM `$table`", []) as [$name, $type, $collation, $null, , , $extra, , $comment]) {
            $extra = strtolower((string) $extra);
            $isJson = str_contains($create, "CHECK (json_valid(`$name`))") || str_contains($create, "CHECK (json_valid(\"$name\"))");
            $isGenerated = 1 === preg_match('/\b(stored|virtual) generated\b/', $extra);
            preg_match('/^\s*["`]'.preg_quote((string) $name, '/').'["`] .*? GENERATED ALWAYS AS \((.*)\) (?:STORED|VIRTUAL)/m', $create, $m);
            $definitions[(string) $name] = [
                // MariaDB gives the integers a width, and a JSON column the type of the text that it is
                'type' => $isJson ? 'json' : (string) preg_replace('/^((?:small|medium|big)?int|tinyint(?!\(1\)))\(\d+\)/', '$1', (string) $type),
                'collation' => null === $collation || $isJson ? null : (string) $collation,
                'nullable' => 'YES' === $null,
                'default' => self::written($create, (string) $name),
                'extra' => $extra,
                'comment' => (string) $comment,
                'generated' => $isGenerated ? $m[1] ?? '' : null,
                'check' => $isJson ? null : self::checkOf($create, (string) $name),
            ];
        }

        return $definitions;
    }

    /** The default value of a column, as SHOW CREATE TABLE writes it: the other descriptions differ for a temporary table. */
    private static function written(string $create, string $column): ?string
    {
        $text = "'(?:[^'\\\\]|\\\\.|'')*'";
        preg_match('/^\s*["`]'.preg_quote($column, '/').'["`] (.*?),?$/m', $create, $m);
        $definition = (string) preg_replace("/ COMMENT $text$/", '', $m[1] ?? '');

        return 1 === preg_match("/ DEFAULT (?<value>\w*(?<group>\((?:[^()']++|$text|(?&group))*\))|$text|\S+)/", $definition, $m) && 'NULL' !== $m['value'] ? $m['value'] : null;
    }

    /** The check that MariaDB keeps in the definition of a column, which a new definition removes. */
    private static function checkOf(string $create, string $column): ?string
    {
        preg_match('/^\s*["`]'.preg_quote($column, '/').'["`] .*? CHECK (\((?:[^()\']++|\'(?:[^\'\\\\]|\\\\.|\'\')*\'|(?1))*\)),?$/m', $create, $m);

        return $m[1] ?? null;
    }

    /** @param array<string, Definition> $definitions */
    private function read(string $name, array $definitions): Table
    {
        $table = new Table($name);
        foreach ($definitions as $column => $definition) {
            $table->columns[$column] = new Column($column, $definition['type'], $definition['nullable'], $definition['default'], str_contains($definition['extra'], 'auto_increment'), generated: $definition['generated']);
        }
        $indexes = [];
        foreach ($this->db->fetchAll("SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SUB_PART IS NOT NULL OR INDEX_TYPE <> 'BTREE' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$name]) as [$index, $column, $notUnique, $isPartial]) {
            $indexes[(string) $index]['columns'][] = (string) $column;
            $indexes[(string) $index]['unique'] = 0 === (int) $notUnique;
            $indexes[(string) $index]['custom'] = ($indexes[(string) $index]['custom'] ?? false) || null === $column || 1 === (int) $isPartial; // an expression has no name
        }
        foreach ($indexes as $index => ['columns' => $columns, 'unique' => $unique, 'custom' => $custom]) {
            if ('PRIMARY' === $index) {
                $table->primaryKey = $columns;
                continue;
            }
            $table->existing[$index] = ['columns' => $columns, 'unique' => $unique, 'constraint' => false, 'custom' => $custom];
            if (!$custom) {
                $table->indexes[] = ['columns' => $columns, 'unique' => $unique];
            }
        }
        $keys = [];
        foreach ($this->db->fetchAll(
            'SELECT k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION', [$name]) as [$key, $target, $from, $to, $onDelete]) {
            $keys[(string) $key] = ['table' => (string) $target, 'columns' => [...$keys[(string) $key]['columns'] ?? [], (string) $from => (string) $to], 'cascade' => 'CASCADE' === $onDelete];
        }
        $table->foreignKeys = array_values($keys);
        $table->comment = (string) ($this->db->fetchAll('SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name])[0][0] ?? '');
        foreach ($this->db->fetchAll("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'", [$name]) as [$check]) {
            $table->checks[(string) $check] = '';
        }

        return $table;
    }

    /** A table whose columns have the family of their type, to recognize a renamed one. */
    private function typed(Table $table): Table
    {
        $typed = clone $table;
        $typed->columns = array_map(function (Column $column) use ($table): Column {
            $type = $this->type($table, $column)[0];
            $type = match (true) {
                1 === preg_match('/int/', $type) => 'INTEGER',
                1 === preg_match('/char|text|enum/', $type) => 'TEXT',
                1 === preg_match('/double|float|decimal/', $type) => 'NUMERIC',
                1 === preg_match('/date|timestamp/', $type) => 'DATETIME',
                default => $type,
            };

            return new Column($column->name, $type, $column->nullable, null === $column->default ? null : 'x', generated: $column->generated);
        }, $table->columns);

        return $typed;
    }
}
