<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/**
 * The PostgreSQL statements that turn the tables of a database into the ones of the entities.
 * What may lose data is written as a comment: the developer decides.
 *
 * @internal
 */
final class SchemaDiff
{
    /** @var list<string> */
    private array $statements = [];
    /** @var list<string> foreign keys to a table created later */
    private array $deferred = [];
    /** @var list<string> columns without a property: they do not prevent the entities from working */
    private array $leftovers = [];
    /** @var list<string> tables without an entity */
    private array $removed = [];
    /** @var list<string> the new tables and columns alone */
    private array $structure = [];
    /** @var list<string> the entities work without them */
    private array $comments = [];

    /**
     * @param array<string, Table> $actual   the tables of the entities, and the ones that may have lost theirs
     * @param array<string, Table> $expected
     * @param list<string>         $created  tables known to be created by Eyrie
     */
    public function __construct(private array $actual, private readonly array $expected, array $created, private readonly History $history)
    {
        $changed = array_intersect_key($expected, $actual);
        $new = array_diff_key($expected, $actual);
        // a table is dropped before the ones it refers to
        foreach (array_reverse($this->byDependency(array_diff_key($actual, $expected))) as $table) {
            $this->removed($table, $new, \in_array($table->name, $created, true));
        }
        foreach ($this->byDependency($new) as $table) {
            $this->create($table);
        }
        foreach ($changed as $name => $table) {
            $this->alter($actual[$name], $table);
        }
    }

    /** @return list<string> what the entities need to work */
    public function required(): array
    {
        return [...$this->statements, ...$this->deferred];
    }

    /** @return list<string> the new tables and columns, that new functions and triggers may use */
    public function structure(): array
    {
        return $this->structure;
    }

    /** @return list<string> the comments on the tables and columns */
    public function comments(): array
    {
        return $this->comments;
    }

    /** @return list<string> the columns without a property, as comments */
    public function leftovers(): array
    {
        return $this->leftovers;
    }

    /** @return list<string> the tables without an entity, as comments */
    public function removedTables(): array
    {
        return $this->removed;
    }

    /**
     * The tables, each one after the ones it refers to, except in a cycle.
     *
     * @param array<string, Table> $tables
     *
     * @return list<Table>
     */
    private function byDependency(array $tables): array
    {
        $sorted = $seen = [];
        $visit = static function (Table $table) use (&$visit, &$sorted, &$seen, $tables): void {
            if (isset($seen[$table->name])) {
                return;
            }
            $seen[$table->name] = true;
            foreach ($table->foreignKeys as $key) {
                if (isset($tables[$key['table']])) {
                    $visit($tables[$key['table']]);
                }
            }
            $sorted[] = $table;
        };
        array_walk($tables, static fn (Table $table) => $visit($table));

        return $sorted;
    }

    private function create(Table $table): void
    {
        $this->actual[$table->name] = $table; // a table can refer to itself
        $lines = array_map(fn (Column $column) => $this->definition($table, $column), array_values($table->columns));
        if (1 < \count($table->primaryKey)) {
            $lines[] = 'PRIMARY KEY ('.self::columns($table->primaryKey).')';
        }
        foreach ($table->indexes as $index) {
            if ($index['unique'] && 1 < \count($index['columns'])) {
                $lines[] = 'UNIQUE ('.self::columns($index['columns']).')';
            }
        }
        foreach ($table->foreignKeys as $key) {
            if (1 === \count($key['columns'])) {
                continue; // in the definition of its column
            }
            if ($this->exists($key['table'])) {
                $lines[] = self::foreignKey($key);
            } else {
                $this->deferred[] = self::addForeignKey($table, $key);
            }
        }
        foreach ($table->checks as $name => $expression) {
            $lines[] = self::check($name, $expression);
        }
        $this->comment($table, null);
        $this->statements[] = $this->structure[] = \sprintf("CREATE TABLE \"%s\" (\n    %s\n);", $table->name, implode(",\n    ", $lines));
        foreach ($table->indexes as $index) {
            if (!$index['unique']) {
                $this->statements[] = self::index($table, $index['columns']);
            }
        }
        array_push($this->statements, ...array_column($table->customIndexes, 'sql'));
    }

    private function alter(Table $actual, Table $table): void
    {
        // a check that refuses what the entity now accepts would stay in the way, and dropping it loses nothing: first, as it may read a column that changes
        foreach (array_keys($actual->checksWithout($table)) as $name) {
            if ($this->history->named($name)) {
                $this->statements[] = \sprintf('ALTER TABLE "%s" DROP CONSTRAINT "%s";', $table->name, $name);
            }
        }
        $added = array_diff_key($table->columns, $actual->columns);
        foreach ($added as $column) {
            $statement = $this->structure[] = \sprintf('ALTER TABLE "%s" ADD COLUMN %s;', $table->name, $this->definition($table, $column));
            if (!$column->nullable && null === $column->default && !$column->identity && null === $column->generated) {
                $statement = \sprintf("-- Fails if \"%s\" has rows: give them a value with a DEFAULT, or add the column without NOT NULL, then UPDATE and SET NOT NULL.\n", $table->name).$statement;
            }
            $this->statements[] = $statement;
        }
        foreach (array_intersect_key($table->columns, $actual->columns) as $name => $column) {
            $this->change($table, $actual, $column);
        }
        if ([] === $actual->primaryKey) {
            $this->statements[] = \sprintf('ALTER TABLE "%s" ADD PRIMARY KEY (%s);', $table->name, self::columns($table->primaryKey));
        } elseif ([] !== array_diff($actual->primaryKey, $table->primaryKey) || [] !== array_diff($table->primaryKey, $actual->primaryKey)) { // in another order, it is the same key
            $this->statements[] = \sprintf("-- The primary key of \"%s\" was (%s): drop the foreign keys that refer to it first.\n-- ALTER TABLE \"%1\$s\" DROP CONSTRAINT \"%s\", ADD PRIMARY KEY (%s);", $table->name, self::columns($actual->primaryKey), $actual->primaryKeyName, self::columns($table->primaryKey));
        }
        foreach ($table->indexes as $index) {
            // the unique constraint of a new column is written with it
            if (!$actual->hasIndex($index['columns'], $index['unique']) && !($index['unique'] && 1 === \count($index['columns']) && isset($added[$index['columns'][0]]))) {
                $this->statements[] = $index['unique'] ? \sprintf('ALTER TABLE "%s" ADD UNIQUE (%s);', $table->name, self::columns($index['columns'])) : self::index($table, $index['columns']);
            }
        }
        foreach ($table->customIndexes as $name => $index) {
            if (!$actual->hasCustomIndex($name)) {
                $this->statements[] = $index['sql'];
            }
        }
        foreach ($table->foreignKeys as $key) {
            if (1 === \count($key['columns']) && isset($added[array_key_first($key['columns'])])) {
                continue; // in the definition of its column
            }
            if (!array_any($actual->foreignKeys, static fn (array $current) => $current['table'] === $key['table'] && $current['columns'] == $key['columns'])) { // in another order, it is the same key
                $this->statements[] = self::addForeignKey($table, $key);
            }
        }
        foreach ($table->checksWithout($actual) as $name => $expression) {
            $this->statements[] = \sprintf("-- Fails if a row of \"%s\" breaks it.\nALTER TABLE \"%1\$s\" ADD %s;", $table->name, self::check($name, $expression));
        }
        $this->comment($table, $actual);
        foreach (array_diff_key($actual->columns, $table->columns) as $column) {
            $this->leftover($table, $column, $added);
        }
        $this->undeclared($actual, $table);
    }

    public static function check(string $name, string $expression): string
    {
        return "CONSTRAINT \"$name\" CHECK ($expression)";
    }

    /** The comments that the database has not. One that is no longer declared is left: it may come from elsewhere. */
    private function comment(Table $table, ?Table $actual): void
    {
        if (null !== $table->comment && $table->comment !== $actual?->comment) {
            $this->comments[] = \sprintf('COMMENT ON TABLE "%s" IS %s;', $table->name, self::text($table->comment));
        }
        foreach ($table->columns as $column) {
            if (null !== $column->comment && $column->comment !== ($actual?->columns[$column->name] ?? null)?->comment) {
                $this->comments[] = self::commentOn($table, $column);
            }
        }
    }

    private static function commentOn(Table $table, Column $column): string
    {
        return \sprintf('COMMENT ON COLUMN "%s"."%s" IS %s;', $table->name, $column->name, self::text((string) $column->comment));
    }

    private static function text(string $text): string
    {
        return "'".str_replace("'", "''", $text)."'";
    }

    /** The indexes, unique constraints and default values that a generated migration created, and that no attribute declares any more. */
    private function undeclared(Table $actual, Table $table): void
    {
        foreach ($actual->existing as $name => ['columns' => $columns, 'unique' => $unique, 'constraint' => $constraint, 'custom' => $custom]) {
            $declared = array_any(array_keys($table->customIndexes), static fn (string $index) => str_ends_with($name, substr($index, -9)))
                || (!$custom && \in_array(['columns' => $columns, 'unique' => $unique], $table->indexes, true));
            // the index of a removed or ignored column goes with it
            $known = $custom || [] === array_diff($columns, array_keys(array_intersect_key($table->columns, $actual->columns)));
            if (!$declared && $known && $this->history->created($table->name, $name, $columns, $unique)) {
                $this->leftovers[] = \sprintf(
                    "-- No attribute declares the %s \"%s\"%s of \"%s\".\n-- Removed? %s",
                    $unique ? 'unique constraint' : 'index',
                    $name,
                    $custom ? '' : ' ('.self::columns($columns).')',
                    $table->name,
                    $constraint ? \sprintf('ALTER TABLE "%s" DROP CONSTRAINT "%s";', $table->name, $name) : \sprintf('DROP INDEX "%s";', $name),
                );
            }
        }
        foreach (array_intersect_key($table->columns, $actual->columns) as $name => $column) {
            if (null === $column->default && null !== $actual->columns[$name]->default && $this->history->gaveDefault($table->name, $name)) {
                $this->leftovers[] = \sprintf("-- No attribute gives a default value to \"%s\".\"%s\".\n-- Removed? ALTER TABLE \"%1\$s\" ALTER COLUMN \"%2\$s\" DROP DEFAULT;", $table->name, $name);
            }
        }
    }

    private function change(Table $table, Table $current, Column $column): void
    {
        $actual = $current->columns[$column->name];
        $alter = \sprintf('ALTER TABLE "%s" ALTER COLUMN "%s" ', $table->name, $column->name);
        if ($column->generated !== $actual->generated) {
            $this->changeExpression($table, $current, $column, $alter);
            if (null !== $column->generated) {
                return;
            }
        }
        if (!ColumnType::accepts($column, $actual->type)) {
            $type = self::type($column->type);
            $statement = \sprintf('%sTYPE %s USING "%s"::%2$s;', $alter, $type, $column->name);
            $this->statements[] = ColumnType::widens($actual->type, $column->type)
                ? $statement
                : \sprintf("-- \"%s\".\"%s\" is a %s: check that its values can be converted.\n-- %s", $table->name, $column->name, self::type($actual->type), $statement);
        }
        if (null !== $column->default && $column->default !== $actual->default) {
            $this->statements[] = $alter."SET DEFAULT {$column->default};";
        }
        if ($column->nullable !== $actual->nullable) {
            $this->statements[] = $column->nullable
                ? $alter.'DROP NOT NULL;'
                : \sprintf("-- Fails if a row has no value: UPDATE \"%s\" first.\n", $table->name).$alter.'SET NOT NULL;';
        }
    }

    private function changeExpression(Table $table, Table $current, Column $column, string $alter): void
    {
        if (null === $column->generated) {
            $this->statements[] = $alter.'DROP EXPRESSION;';

            return;
        }
        $statements = [
            \sprintf('ALTER TABLE "%s" DROP COLUMN "%s";', $table->name, $column->name),
            \sprintf('ALTER TABLE "%s" ADD COLUMN %s;', $table->name, $this->definition($table, $column)),
        ];
        foreach ($table->indexes as $index) {
            // dropped with the column; the unique constraint of a single column is in its definition
            if (\in_array($column->name, $index['columns'], true) && !($index['unique'] && 1 === \count($index['columns']))) {
                $statements[] = $index['unique'] ? \sprintf('ALTER TABLE "%s" ADD UNIQUE (%s);', $table->name, self::columns($index['columns'])) : self::index($table, $index['columns']);
            }
        }
        foreach ($table->customIndexes as $index) {
            if (\in_array($column->name, $index['columns'], true)) {
                $statements[] = $index['sql'];
            }
        }
        foreach ($table->checksOn($column->name) as $name => $expression) {
            if (null !== $existing = $current->checkNamed($name)) {
                array_unshift($statements, \sprintf('ALTER TABLE "%s" DROP CONSTRAINT "%s";', $table->name, $existing));
                $statements[] = \sprintf('ALTER TABLE "%s" ADD %s;', $table->name, self::check($name, $expression));
            }
        }
        $actual = $current->columns[$column->name];
        if (null !== $column->comment && $column->comment === $actual->comment) {
            $statements[] = self::commentOn($table, $column);
        }
        $this->statements[] = null !== $actual->generated
            ? implode("\n", $statements) // computed again from the other columns: nothing is lost
            : \sprintf("-- \"%s\".\"%s\" becomes a computed column: this loses its current values.\n-- ", $table->name, $column->name).implode("\n-- ", $statements);
    }

    /** @param array<string, Column> $added */
    private function leftover(Table $table, Column $column, array $added): void
    {
        $lines = [\sprintf('-- No property is mapped to "%s"."%s".', $table->name, $column->name)];
        foreach ($added as $new) {
            if (ColumnType::accepts($new, $column->type)) {
                $lines[] = \sprintf('-- Renamed? Run this instead of adding "%s": ALTER TABLE "%s" RENAME COLUMN "%s" TO "%1$s";', $new->name, $table->name, $column->name);
            }
        }
        $lines[] = \sprintf('-- Removed? This loses its data: ALTER TABLE "%s" DROP COLUMN "%s";', $table->name, $column->name);
        $this->leftovers[] = implode("\n", $lines);
    }

    /** @param array<string, Table> $new */
    private function removed(Table $table, array $new, bool $created): void
    {
        $lines = [\sprintf('-- No entity uses the table "%s"%s', $table->name, $created ? '.' : ', which Eyrie did not create: it may belong to something else.')];
        foreach ($new as $candidate) {
            if (self::resembles($table, $candidate)) {
                $lines[] = \sprintf('-- Renamed? Run this instead of creating "%s" and its indexes: ALTER TABLE "%s" RENAME TO "%1$s";', $candidate->name, $table->name);
            }
        }
        $lines[] = \sprintf('-- Removed? This loses its data: DROP TABLE "%s";', $table->name);
        $this->removed[] = implode("\n", $lines);
    }

    /** Whether a table has every column of the other one: an entity can be renamed and changed at the same time. */
    private static function resembles(Table $actual, Table $new): bool
    {
        $common = array_filter(
            array_intersect_key($new->columns, $actual->columns),
            static fn (Column $column) => ColumnType::accepts($column, $actual->columns[$column->name]->type),
        );

        return \count($common) === min(\count($new->columns), \count($actual->columns));
    }

    private function definition(Table $table, Column $column): string
    {
        $sql = \sprintf('"%s" %s', $column->name, self::type($column->type));
        if ($column->identity) {
            $sql .= ' GENERATED BY DEFAULT AS IDENTITY';
        }
        if ([$column->name] === $table->primaryKey) {
            $sql .= ' PRIMARY KEY';
        } elseif (!$column->nullable) {
            $sql .= ' NOT NULL';
        }
        if (null !== $column->default) {
            $sql .= ' DEFAULT '.$column->default;
        }
        if (null !== $column->generated) {
            $sql .= " GENERATED ALWAYS AS ({$column->generated}) STORED";
        }
        if (\in_array(['columns' => [$column->name], 'unique' => true], $table->indexes, true)) {
            $sql .= ' UNIQUE';
        }
        foreach ($table->foreignKeys as $key) {
            if ([$column->name] !== array_keys($key['columns'])) {
                continue;
            }
            if ($this->exists($key['table'])) {
                $sql .= self::references($key);
            } else {
                $this->deferred[] = self::addForeignKey($table, $key);
            }
        }

        return $sql;
    }

    /** Whether a foreign key can already refer to a table: the other ones are created later. */
    private function exists(string $table): bool
    {
        return isset($this->actual[$table]) || !isset($this->expected[$table]);
    }

    /** @param array{table: string, columns: non-empty-array<string, string>, cascade: bool} $key */
    private static function addForeignKey(Table $table, array $key): string
    {
        return \sprintf('ALTER TABLE "%s" ADD %s;', $table->name, self::foreignKey($key));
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
    private static function index(Table $table, array $columns): string
    {
        return \sprintf('CREATE INDEX ON "%s" (%s);', $table->name, self::columns($columns));
    }

    /** @param list<string> $columns */
    private static function columns(array $columns): string
    {
        return '"'.implode('", "', $columns).'"';
    }

    /** As usually written: `TIMESTAMPTZ`, `VARCHAR(50)`. */
    private static function type(string $type): string
    {
        $type = (string) preg_replace(['/^timestamp(\(\d\))? with time zone/', '/^timestamp(\(\d\))? without time zone/', '/^character varying/'], ['timestamptz$1', 'timestamp$1', 'varchar'], $type);

        return str_contains($type, '"') ? $type : strtoupper($type);
    }
}
