<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Exception\MappingException;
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
    /** @var array<string, string> expressions by name: the end of the name is a hash of the declared one, as for the custom indexes */
    public array $checks = [];
    /** @var array<string, string> the checks on a column that is never compared: they are left in the database */
    private array $forgotten = [];
    public ?string $comment = null;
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

    /** Removes a column, with its foreign key, the indexes and the checks using it. */
    public function forget(string $column): void
    {
        unset($this->columns[$column]);
        $this->foreignKeys = array_values(array_filter($this->foreignKeys, static fn (array $key) => !isset($key['columns'][$column])));
        $this->indexes = array_values(array_filter($this->indexes, static fn (array $index) => !\in_array($column, $index['columns'], true)));
        $this->customIndexes = array_filter($this->customIndexes, static fn (array $index) => !\in_array($column, $index['columns'], true));
        $this->forgotten = $this->checksOn($column) + $this->forgotten;
        $this->checks = array_diff_key($this->checks, $this->forgotten);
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

    /** The databases rewrite the expression of a check: the end of its name is a hash of the declared one. */
    public function addCheck(string $expression): void
    {
        $expression = self::line($expression);
        if (str_contains(self::withoutTexts($expression), '--')) {
            throw new MappingException("A check of the table \"{$this->name}\" has a comment, which would hide the end of its line: $expression");
        }
        $this->checks[self::label([$this->name, $expression]).'_'.substr(hash('sha256', 'CHECK '.$expression), 0, 8)] = $expression;
    }

    /**
     * The checks that the other table has not, compared by the hash at the end of their name: the table may have been renamed.
     *
     * @return array<string, string>
     */
    public function checksWithout(self $other): array
    {
        return array_filter($this->checks, static fn (string $name) => null === $other->checkNamed($name), \ARRAY_FILTER_USE_KEY);
    }

    /** The name in this table of a check of another one, found by its hash: one on an ignored column too. */
    public function checkNamed(string $name): ?string
    {
        return array_find(array_keys($this->checks + $this->forgotten), static fn (string $own) => self::hash($own) === self::hash($name));
    }

    /** @return array<string, string> the checks that name a column */
    public function checksOn(string $column): array
    {
        return array_filter($this->checks + $this->forgotten, static fn (string $expression) => 1 === preg_match('/\b'.preg_quote($column, '/').'\b/i', self::withoutTexts($expression)));
    }

    /** An expression or a comment on one line: the generated migrations are read line by line. */
    public static function line(string $text): string
    {
        return trim((string) preg_replace('/\s*[\r\n]\s*/', ' ', $text)); // \R would match a byte of some letters
    }

    private static function hash(string $name): string
    {
        return substr($name, -9);
    }

    private static function withoutTexts(string $expression): string
    {
        return (string) preg_replace("/'(?:[^']|'')*'/", "''", $expression);
    }

    /** @param list<string> $words */
    private static function label(array $words): string
    {
        return rtrim(substr(trim((string) preg_replace('/\W+/', '_', strtolower(implode('_', $words))), '_'), 0, 54), '_');
    }
}
