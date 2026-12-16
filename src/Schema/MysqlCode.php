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
 * The functions and procedures of the `.sql` files, and the triggers of the entities, compared with a MySQL or MariaDB database. A
 * trigger has its body in a file. MySQL cannot cancel the creation of a function to compare it: a hash of its file is kept
 * in its comment.
 *
 * @internal
 */
final readonly class MysqlCode
{
    private const string MARK = 'eyrie:';
    private const string ROUTINE = '/^CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?(?:OR\s+REPLACE\s+)?(FUNCTION|PROCEDURE)\s+(?:IF\s+NOT\s+EXISTS\s+)?["`]?(\w+)["`]?/i';

    /**
     * @param string|null  $directory the `.sql` files, with one function, procedure or body of a trigger each
     * @param list<string> $ignored   functions and triggers whose removal is never proposed: names or patterns
     */
    public function __construct(private Database $db, private ?string $directory, private array $ignored)
    {
    }

    /**
     * @param array<string, Table> $tables     the ones of the entities, with their triggers
     * @param string               $migrations the generated migrations: they tell which functions and triggers Eyrie created
     *
     * @return array{required: list<string>, removed: list<string>} statements, and comments for what has no definition any more
     */
    public function diff(array $tables, string $migrations): array
    {
        $files = DatabaseCode::files($this->directory);
        $routines = $bodies = $required = [];
        foreach ($files as $path => $sql) {
            $sql = self::statement($sql);
            if (1 === preg_match(self::ROUTINE, $sql, $m)) {
                // MySQL has no OR REPLACE
                $routines[strtoupper($m[1]).' '.$m[2]] = (string) preg_replace('/^(CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?)OR\s+REPLACE\s+/i', '$1', $sql);
            } else {
                $bodies[basename($path, '.sql')] = ['path' => $path, 'sql' => $sql];
            }
        }
        $actual = $this->routines();
        foreach ($routines as $key => $sql) {
            $mark = self::MARK.substr(hash('sha256', $sql), 0, 16);
            if (($actual[$key] ?? null) === $mark) {
                continue;
            }
            [$kind, $name] = explode(' ', $key, 2);
            array_push($required, "DROP $kind IF EXISTS `$name`;", self::delimited($sql), "ALTER $kind `$name` COMMENT '$mark';");
        }

        $existing = $this->triggers();
        $used = $triggers = [];
        foreach ($tables as $table) {
            foreach ($table->triggers as $trigger) {
                $body = $bodies[$trigger->function]['sql'] ?? throw new MigrationException("The trigger {$trigger->name} of {$table->name} needs its body in a file {$trigger->function}.sql, in the directory of the functions");
                $used[$trigger->function] = true;
                foreach (self::events($table->name, $trigger) as $name => [$timing, $event]) {
                    $triggers["TRIGGER $name"] = true;
                    if (($existing[$name] ?? null) === [$table->name, $timing, $event, $body]) {
                        continue;
                    }
                    array_push($required, "DROP TRIGGER IF EXISTS `$name`;", self::delimited("CREATE TRIGGER `$name` $timing $event ON `{$table->name}` FOR EACH ROW\n$body"));
                }
            }
        }
        foreach (array_diff_key($bodies, $used) as ['path' => $path]) {
            throw new MigrationException("$path defines no function or procedure, and is not the body of a trigger");
        }

        preg_match_all('/CREATE\s+(FUNCTION|PROCEDURE|TRIGGER)\s+["`]?(\w+)["`]?/i', $migrations, $matches, \PREG_SET_ORDER);
        $created = array_unique(array_map(static fn (array $match) => strtoupper($match[1]).' '.$match[2], $matches));
        $removed = [];
        foreach (array_intersect($created, [...array_keys($actual), ...array_map(static fn (string $name) => "TRIGGER $name", array_keys($existing))]) as $key) {
            [$kind, $name] = explode(' ', $key, 2);
            if (!isset($routines[$key]) && !isset($triggers[$key]) && !array_any($this->ignored, static fn (string $pattern) => fnmatch($pattern, $name))) {
                $removed[] = \sprintf("-- No %s the %s `%s`.\n-- Removed? DROP %s `%3\$s`;", 'TRIGGER' === $kind ? 'entity declares' : 'file defines', strtolower($kind), $name, $kind);
            }
        }

        return ['required' => $required, 'removed' => $removed];
    }

    /**
     * A trigger of MySQL has one event, and a name that is unique in the database.
     *
     * @return array<string, array{string, string}> timing and event, by name
     */
    private static function events(string $table, Trigger $trigger): array
    {
        if (null !== $trigger->when || 'row' !== $trigger->each) {
            throw new MigrationException("The trigger {$trigger->name} of $table has the option `".(null === $trigger->when ? 'each' : 'when').'`, which MySQL and MariaDB do not have: write the condition in its body');
        }
        $events = [];
        foreach ([...$trigger->before, ...$trigger->after] as $event) {
            if ('truncate' === $event) {
                throw new MigrationException("MySQL and MariaDB run no trigger for TRUNCATE: see {$trigger->name} of $table");
            }
            $name = "{$table}_{$trigger->name}_$event";
            $events[64 >= \strlen($name) ? $name : substr($name, 0, 55).'_'.substr(hash('sha256', $name), 0, 8)] = [[] === $trigger->before ? 'AFTER' : 'BEFORE', strtoupper($event)];
        }

        return $events;
    }

    /** The statement of a file, without the comments before it and its last semicolon. */
    private static function statement(string $sql): string
    {
        $sql = (string) preg_replace('/\G\s*(?:--(?=\s)[^\n]*(?:\n|$)|\/\*.*?\*\/)/s', '', str_replace("\r\n", "\n", $sql));

        return rtrim(trim($sql), "; \n\t");
    }

    /** A body has its own semicolons: the `mysql` client needs another delimiter around it. */
    private static function delimited(string $sql): string
    {
        return "DELIMITER //\n$sql //\nDELIMITER ;";
    }

    /** @return array<string, string> their comments, by kind and name */
    private function routines(): array
    {
        $routines = [];
        foreach ($this->db->fetchAll('SELECT ROUTINE_TYPE, ROUTINE_NAME, ROUTINE_COMMENT FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()', []) as [$kind, $name, $comment]) {
            $routines["$kind $name"] = (string) $comment;
        }

        return $routines;
    }

    /** @return array<string, array{string, string, string, string}> table, timing, event and body, by name */
    private function triggers(): array
    {
        $triggers = [];
        foreach ($this->db->fetchAll('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()', []) as [$name, $table, $timing, $event, $body]) {
            $triggers[(string) $name] = [(string) $table, (string) $timing, (string) $event, (string) $body];
        }

        return $triggers;
    }
}
