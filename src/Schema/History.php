<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/**
 * What the generated migrations created, under its current name. An index, a unique constraint or a default value that no
 * attribute declares is only proposed for removal when it comes from them: another one was added on purpose.
 *
 * @internal
 */
final class History
{
    private const string NAME = '"([^"]+)"';

    /** @var array<string, array{indexes: list<list<string>>, uniques: list<list<string>>, defaults: array<string, true>}> by table */
    private array $tables = [];
    /** @var array<string, true> names of the indexes with options, and of the checks */
    private array $named = [];

    /** @param string $sql the generated migrations, in order */
    public function __construct(string $sql)
    {
        $statements = explode(";\n", (string) preg_replace('/^\s*--.*\n?/m', '', $sql."\n"));
        preg_match_all('/^(?:\s*|ALTER TABLE '.self::NAME.' ADD )CONSTRAINT '.self::NAME.' CHECK \(/m', $sql, $checks);
        $this->named = array_fill_keys($checks[2], true);
        foreach (array_map(trim(...), $statements) as $statement) {
            match (true) {
                $this->matches('/^CREATE TABLE '.self::NAME.' \((.*)\)$/s', $statement, $m) => array_map(fn (string $line) => $this->column($m[1], $line), explode("\n", $m[2])),
                $this->matches('/^ALTER TABLE '.self::NAME.' ADD COLUMN (.*)$/s', $statement, $m) => $this->column($m[1], $m[2]),
                $this->matches('/^ALTER TABLE '.self::NAME.' ADD (UNIQUE \(.*\))$/s', $statement, $m) => $this->column($m[1], $m[2]),
                $this->matches('/^ALTER TABLE '.self::NAME.' ALTER COLUMN '.self::NAME.' SET DEFAULT/', $statement, $m) => $this->table($m[1])['defaults'][$m[2]] = true,
                $this->matches('/^CREATE INDEX ON '.self::NAME.' \((.*)\)$/s', $statement, $m) => $this->table($m[1])['indexes'][] = self::names($m[2]),
                $this->matches('/^CREATE (?:UNIQUE )?INDEX '.self::NAME.' ON /', $statement, $m) => $this->named[$m[1]] = true,
                $this->matches('/^ALTER TABLE '.self::NAME.' RENAME TO '.self::NAME.'$/', $statement, $m) => $this->rename($m[1], $m[2]),
                $this->matches('/^ALTER TABLE '.self::NAME.' RENAME COLUMN '.self::NAME.' TO '.self::NAME.'$/', $statement, $m) => $this->renameColumn($m[1], $m[2], $m[3]),
                default => null,
            };
        }
    }

    /** @param list<string> $columns */
    public function created(string $table, string $index, array $columns, bool $unique): bool
    {
        return isset($this->named[$index]) || \in_array($columns, $this->tables[$table][$unique ? 'uniques' : 'indexes'] ?? [], true);
    }

    /** Whether a migration created an index with options, or a check, of this name. */
    public function named(string $name): bool
    {
        return isset($this->named[$name]);
    }

    public function gaveDefault(string $table, string $column): bool
    {
        return isset($this->tables[$table]['defaults'][$column]);
    }

    /**
     * @param array<string>|null $matches
     *
     * @param-out array<string> $matches
     */
    private function matches(string $pattern, string $statement, ?array &$matches): bool
    {
        return 1 === preg_match($pattern, $statement, $matches);
    }

    /** A line of CREATE TABLE, or what ADD COLUMN adds. */
    private function column(string $table, string $definition): void
    {
        $definition = rtrim(trim($definition), ',');
        if (1 === preg_match('/^UNIQUE \((.*)\)$/', $definition, $m)) {
            $this->table($table)['uniques'][] = self::names($m[1]);
        } elseif (1 === preg_match('/^'.self::NAME.' /', $definition, $m)) {
            if (1 === preg_match('/ UNIQUE\b/', $definition)) {
                $this->table($table)['uniques'][] = [$m[1]];
            }
            if (str_contains($definition, ' DEFAULT ')) {
                $this->table($table)['defaults'][$m[1]] = true;
            }
        }
    }

    /** @return array{indexes: list<list<string>>, uniques: list<list<string>>, defaults: array<string, true>} */
    private function &table(string $name): array
    {
        $this->tables[$name] ??= ['indexes' => [], 'uniques' => [], 'defaults' => []];

        return $this->tables[$name];
    }

    private function rename(string $from, string $to): void
    {
        if (isset($this->tables[$from])) {
            $this->tables[$to] = $this->tables[$from];
            unset($this->tables[$from]);
        }
    }

    private function renameColumn(string $table, string $from, string $to): void
    {
        $state = &$this->table($table);
        foreach (['indexes', 'uniques'] as $kind) {
            foreach ($state[$kind] as $i => $columns) {
                $state[$kind][$i] = array_map(static fn (string $column) => $column === $from ? $to : $column, $columns);
            }
        }
        if (isset($state['defaults'][$from])) {
            $state['defaults'][$to] = true;
        }
    }

    /** @return list<string> */
    private static function names(string $list): array
    {
        preg_match_all('/'.self::NAME.'/', $list, $m);

        return $m[1];
    }
}
