<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Database;
use Eyrie\Exception\MigrationException;
use Eyrie\Mapping\Trigger;

/**
 * The functions and procedures of the `.sql` files, and the triggers of the entities, compared with the database.
 * Nothing parses their SQL: they are run in a transaction that is always rolled back, and PostgreSQL tells what changed.
 *
 * @internal
 */
final readonly class DatabaseCode
{
    /** The name, identity and definition of the functions, procedures and triggers; `ctid` changes when one is replaced. */
    private const string OBJECTS = "
        SELECT CASE p.prokind WHEN 'p' THEN 'PROCEDURE' ELSE 'FUNCTION' END, p.proname, p.oid::regprocedure::text, pg_get_functiondef(p.oid), p.ctid::text
        FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE p.prokind IN ('f', 'p') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\\_temp%'
            AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
        UNION ALL
        SELECT 'TRIGGER', t.tgname, quote_ident(t.tgname) || ' ON ' || t.tgrelid::regclass, pg_get_triggerdef(t.oid), t.ctid::text
        FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
        WHERE NOT t.tgisinternal AND pg_table_is_visible(c.oid)
        ORDER BY 1 DESC, 3";

    /**
     * @param string|null  $directory the `.sql` files, with one function or procedure each
     * @param list<string> $ignored   functions and triggers whose removal is never proposed: names or patterns
     */
    public function __construct(private Database $db, private ?string $directory, private array $ignored)
    {
    }

    /**
     * @param list<string>         $structure  the tables and columns to create before
     * @param array<string, Table> $tables     the ones of the entities, with their triggers
     * @param string               $migrations the generated migrations: they tell which functions and triggers Eyrie created
     *
     * @return array{required: list<string>, removed: list<string>} statements, and comments for what has no definition any more
     */
    public function diff(array $structure, array $tables, string $migrations): array
    {
        $files = self::files($this->directory);
        $triggers = array_merge(...array_values(array_map(static fn (Table $table) => array_map(static fn (Trigger $trigger) => self::trigger($table->name, $trigger), array_values($table->triggers)), $tables)));
        preg_match_all('/CREATE\s+(?:OR\s+REPLACE\s+)?(FUNCTION|PROCEDURE|TRIGGER)\s+(?:"?\w+"?\.)?"?([\w$]+)"?/i', $migrations, $matches, \PREG_SET_ORDER);
        $created = array_map(static fn (array $match) => strtoupper($match[1]).' '.strtolower($match[2]), $matches);
        if ([] === $files && [] === $triggers && [] === $created) {
            return ['required' => [], 'removed' => []];
        }

        $result = ['required' => [], 'removed' => []];
        try {
            $this->db->transaction(function () use ($files, $triggers, $structure, $created, &$result): void {
                $result = $this->compare($files, $triggers, $structure, $created);
                throw new Rollback();
            });
        } catch (Rollback) {
        }

        return $result;
    }

    /**
     * @param array<string, string> $files
     * @param list<string>          $triggers
     * @param list<string>          $structure
     * @param list<string>          $created
     *
     * @return array{required: list<string>, removed: list<string>}
     */
    private function compare(array $files, array $triggers, array $structure, array $created): array
    {
        $original = $this->objects();
        // a column that a table with rows refuses: the migration has to be completed, and what depends on it cannot be compared
        $complete = [] === $structure || null === $this->attempt(implode("\n", $structure));
        $required = $defined = [];

        // a function may use one of another file: the ones that fail are tried again after the others
        do {
            $progress = false;
            $errors = [];
            foreach ($files as $path => $sql) {
                $before = $this->objects();
                $error = $this->attempt($sql);
                // another type of result: PostgreSQL cannot replace the function, and names the one to drop in its hint
                if (null !== $error && 1 === preg_match('/DROP (?:FUNCTION|PROCEDURE|ROUTINE) .+\)/', $error, $drop)) {
                    $sql = "$drop[0];\n$sql";
                    $error = $this->attempt($sql);
                }
                if (null !== $error) {
                    $errors[$path] = $error;
                    continue;
                }
                $touched = array_filter($this->objects(), static fn (array $object, string $key) => ($before[$key]['row'] ?? null) !== $object['row'], \ARRAY_FILTER_USE_BOTH);
                if ([] === $touched) {
                    throw new MigrationException("$path defines no function or procedure");
                }
                if (array_any($touched, static fn (array $object, string $key) => ($original[$key]['definition'] ?? null) !== $object['definition'])) {
                    $required[] = rtrim($sql, "; \n\r\t").';';
                }
                $defined += $touched;
                unset($files[$path]);
                $progress = true;
            }
        } while ($progress && [] !== $files);
        foreach ($files as $path => $sql) {
            $required[] = $complete ? throw new MigrationException("$path: {$errors[$path]}") : rtrim($sql, "; \n\r\t").';';
        }

        foreach ($triggers as $sql) {
            $before = $this->objects();
            $error = $this->attempt($sql);
            if (null !== $error) {
                $required[] = $complete ? throw new MigrationException("$sql\n$error") : $sql;
                continue;
            }
            foreach ($this->objects() as $key => $object) {
                if (($before[$key]['row'] ?? null) !== $object['row']) {
                    $defined[$key] = $object;
                    if (($original[$key]['definition'] ?? null) !== $object['definition']) {
                        $required[] = $sql;
                    }
                }
            }
        }

        $removed = [];
        foreach (array_diff_key($original, $defined) as ['kind' => $kind, 'name' => $name, 'identity' => $identity]) {
            if (\in_array($kind.' '.strtolower($name), $created, true) && !array_any($this->ignored, static fn (string $pattern) => fnmatch($pattern, $name))) {
                $removed[] = \sprintf("-- No %s the %s %s.\n-- Removed? DROP %s %s;", 'TRIGGER' === $kind ? 'entity declares' : 'file defines', strtolower($kind), $identity, $kind, $identity);
            }
        }

        return ['required' => $required, 'removed' => $removed];
    }

    /** @return string|null the error, after which the transaction can go on */
    private function attempt(string $sql): ?string
    {
        try {
            $this->db->transaction(static fn (Database $db) => $db->pdo->exec($sql));

            return null;
        } catch (\PDOException $e) {
            return $e->getMessage();
        }
    }

    /** @return array<string, array{kind: string, name: string, identity: string, definition: string, row: string}> */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->db->fetchAll(self::OBJECTS, []) as $row) {
            [$kind, $name, $identity, $definition, $ctid] = array_map(strval(...), $row);
            $objects[$kind.' '.$identity] = ['kind' => $kind, 'name' => $name, 'identity' => $identity, 'definition' => $definition, 'row' => $ctid];
        }

        return $objects;
    }

    private static function trigger(string $table, Trigger $trigger): string
    {
        return \sprintf(
            "CREATE OR REPLACE TRIGGER \"%s\" %s %s ON \"%s\"\n    FOR EACH %s%s EXECUTE FUNCTION %s();",
            $trigger->name,
            [] === $trigger->before ? 'AFTER' : 'BEFORE',
            strtoupper(implode(' OR ', [...$trigger->before, ...$trigger->after])),
            $table,
            strtoupper($trigger->each),
            null === $trigger->when ? '' : " WHEN ({$trigger->when})",
            $trigger->function,
        );
    }

    /** @return array<string, string> SQL by path */
    public static function files(?string $directory): array
    {
        if (null === $directory || !is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'sql' === $file->getExtension()) {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
