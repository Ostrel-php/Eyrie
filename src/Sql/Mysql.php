<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Database;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\ColumnType;

/**
 * MySQL, in a session where the SQL is the one of the standard, where a value is refused instead of being cut, and where
 * texts are compared exactly (ADR 0024). MariaDB has its own class for what differs.
 *
 * @internal
 */
class Mysql implements Dialect
{
    private ?\PDO $pdo = null;
    private ?int $step = null;
    /** Whether the server knows the time zones by their names, null when it was not asked. */
    private ?bool $hasZones = null;
    /** @var array<string, list<array{mode: string, name: string}>> parameters by procedure, bounded by their number */
    private array $procedures = [];

    public function driver(): string
    {
        return 'mysql';
    }

    /** The name of the database, in the messages. */
    public function name(): string
    {
        return 'MySQL';
    }

    /** The one where a text only equals itself. */
    public function collation(): string
    {
        return 'utf8mb4_0900_bin';
    }

    /** The oldest version with long-term support. */
    protected function oldest(): string
    {
        return '8.4';
    }

    /** Other variables of the session, after a comma. */
    protected function session(string $version): string
    {
        return '';
    }

    protected function zoneTool(): string
    {
        return 'mysql_tzinfo_to_sql';
    }

    /** MariaDB has the PDO driver of MySQL: only its version tells it apart. */
    public static function isMariadb(\PDO $pdo): bool
    {
        $version = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);

        return \is_string($version) && false !== stripos($version, 'mariadb');
    }

    public function connect(\PDO $pdo, bool $opened): void
    {
        $server = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        // MariaDB may give 5.5.5-10.11.20-MariaDB
        $version = \is_string($server) && 1 === preg_match('/(\d+\.\d+\.\d+)(?:-MariaDB|(?!.*MariaDB))/i', $server, $m) ? $m[1] : '0';
        if (version_compare($version, $this->oldest(), '<')) {
            throw new LogicException(\sprintf('Eyrie needs %s %s or later, this one is %s', $this->name(), $this->oldest(), $version));
        }
        $this->pdo = $pdo;
        $this->hasZones = null;
        try {
            // PDO escapes the values with the character set of its own connection: another one for the server would let a value
            // end its text. It is therefore refused here, without another round trip, and not changed.
            $pdo->exec("SET SESSION sql_mode = 'ANSI_QUOTES,PIPES_AS_CONCAT,STRICT_ALL_TABLES,ONLY_FULL_GROUP_BY,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', "
                ."time_zone = IF(@@character_set_client = 'utf8mb4', '+00:00', 'another character set'), lc_time_names = 'en_US', collation_connection = '{$this->collation()}'".$this->session($version));
        } catch (\PDOException $e) {
            throw str_contains($e->getMessage(), 'another character set') ? new LogicException('Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection', previous: $e) : $e;
        }
    }

    public function translator(Metadata|array $root, string $alias = 't0', bool $filters = true): SqlTranslator
    {
        return new MysqlTranslator($root, $this, $alias, $filters);
    }

    /**
     * A number compared with a text is sent as a text, and the other way round: for MySQL, 0 equals every text that does not
     * start with a number, and 1 equals '1abc'.
     */
    public function value(mixed $value, ?string $sqlType = null): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return match (null === $sqlType ? '' : ColumnType::base(ColumnType::normalize($sqlType))) {
                'date' => $value->format('Y-m-d'),
                'timestamp without time zone' => $value->format('Y-m-d H:i:s.u'),
                'time without time zone' => $value->format('H:i:s.u'),
                default => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            };
        }
        if (\is_object($value) && !$value instanceof \BackedEnum && null !== $type = Converter::valueType($value::class)) {
            return $this->value(($type->to)($value), $sqlType);
        }
        $value = Converter::toDb($value);

        return match (true) {
            'text' === $sqlType && (\is_int($value) || \is_float($value)) => (string) $value,
            'number' === $sqlType && \is_string($value) => is_numeric($value) ? $value + 0 : throw new InvalidArgumentException('A number is expected, '.json_encode($value, \JSON_INVALID_UTF8_SUBSTITUTE).' given'),
            default => $value,
        };
    }

    public function type(string $phpType, ?string $sqlType): string
    {
        return is_a($phpType, \DateTimeInterface::class, true) && null === SqlTranslator::zoneless($sqlType) ? Converter::UTC.$phpType : $phpType;
    }

    public function json(string $sql, bool $negated): string
    {
        return $sql.($negated ? ' <> ' : ' = ').'CAST(? AS JSON)';
    }

    /** UTC is the only name that needs no table of time zones. */
    public function zone(\DateTimeZone $zone): string
    {
        return \in_array($zone->getName(), ['UTC', 'Z'], true) ? '+00:00' : $zone->getName();
    }

    public function integer(): string
    {
        return '?';
    }

    /**
     * The conversion to an unknown time zone is null, and not an error.
     *
     * @param list<mixed> $params
     */
    public function statement(string $sql, array $params): string
    {
        if (true !== $this->hasZones && str_contains($sql, 'CONVERT_TZ(') && array_any($params, static fn (mixed $value) => \is_string($value) && 1 === preg_match('#^[A-Z][A-Za-z_]+(/[\w+-]+)+$#', $value))) {
            $result = $this->pdo?->query("SELECT CONVERT_TZ('2000-01-01 00:00:00', '+00:00', 'Europe/Paris') IS NOT NULL");
            $this->hasZones = $result instanceof \PDOStatement && 1 === (int) $result->fetchColumn();
            if (!$this->hasZones) {
                throw new LogicException(\sprintf('%s does not know the time zones by their names: load them once with %s, or set the time zone of PHP to UTC', $this->name(), $this->zoneTool()));
            }
        }

        return $sql;
    }

    public function in(array $values): string
    {
        $type = match (true) {
            !array_any($values, static fn (mixed $value) => !\is_int($value) && !\is_bool($value)) => 'BIGINT',
            !array_any($values, static fn (mixed $value) => !\is_int($value) && !\is_float($value)) => 'DOUBLE',
            default => 'LONGTEXT',
        };

        return " IN (SELECT v FROM JSON_TABLE(?, '$[*]' COLUMNS (v $type PATH '$')) j)";
    }

    public function list(array $values): string
    {
        return new Sqlite()->list(self::distinct($values));
    }

    public function tuples(array $columns, array $types, array $rows, array &$params): string
    {
        $params[] = json_encode(self::distinct($rows), \JSON_THROW_ON_ERROR);
        $names = $definitions = [];
        foreach ($types as $i => $type) {
            $names[] = "v$i";
            $definitions[] = \sprintf("v%d %s PATH '$[%1\$d]'", $i, \in_array($type, ['bigint', 'integer', 'smallint', 'boolean'], true) ? 'BIGINT' : 'LONGTEXT');
        }

        return \sprintf("(%s) IN (SELECT %s FROM JSON_TABLE(?, '$[*]' COLUMNS (%s)) j)", implode(', ', $columns), implode(', ', $names), implode(', ', $definitions));
    }

    /**
     * With some plans, MySQL 8.4 joins the list of an IN, and returns a row for each time that its value is in it.
     *
     * @param array<mixed> $values
     *
     * @return list<mixed>
     */
    private static function distinct(array $values): array
    {
        $distinct = [];
        foreach ($values as $value) {
            $distinct[\is_string($value) || \is_int($value) ? (string) $value : json_encode($value, \JSON_THROW_ON_ERROR)] ??= $value;
        }

        return array_values($distinct);
    }

    public function subquery(string $select, string $alias, array $columns): string
    {
        return "($select) AS $alias (".implode(', ', $columns).')';
    }

    public function sort(string $sql, array $own, bool $descending, bool $nullable, array &$params): string
    {
        array_push($params, ...$own, ...$nullable ? $own : []);

        return ($nullable ? "$sql IS NULL".($descending ? ' DESC, ' : ', ') : '').$sql.($descending ? ' DESC' : ' ASC');
    }

    /** The average of integers is a decimal number, with four digits. */
    public function average(string $sql): string
    {
        return "AVG($sql + 0e0)";
    }

    /** MySQL 8.4 may turn it into a semijoin that forgets a part of its conditions, and read the rows that they hide. */
    public function exists(): string
    {
        return 'EXISTS (SELECT /*+ NO_SEMIJOIN() */ 1';
    }

    /** A statement reads the table that it changes through a derived table only. */
    public function among(string $keys, string $select): string
    {
        return "($keys) IN (SELECT * FROM ($select) w)";
    }

    public function refusesItself(string $where, string $table): bool
    {
        return str_contains($where, "\"$table\"");
    }

    public function page(?int $limit, int $offset): string
    {
        return (null === $limit ? (0 < $offset ? ' LIMIT 18446744073709551615' : '') : ' LIMIT '.$limit).(0 < $offset ? ' OFFSET '.$offset : '');
    }

    public function lock(bool $share, bool $skipLocked, bool $noWait): string
    {
        return ($share ? ' FOR SHARE' : ' FOR UPDATE').' OF t0'.($skipLocked ? ' SKIP LOCKED' : '').($noWait ? ' NOWAIT' : '');
    }

    public function lockNotAvailable(\PDOException $e, string $sql): bool
    {
        return 3572 === ($e->errorInfo[1] ?? null);
    }

    /** The keys of a statement follow each other: see Persister::number(). */
    public function insertedRows(int $columns): int
    {
        return intdiv($this->maxParameters(), max(1, $columns));
    }

    /**
     * The first key that the server numbered for the last INSERT, and the difference between two of them.
     *
     * @return array{int, int}
     */
    public function numbered(): array
    {
        $first = (int) $this->pdo?->lastInsertId(); // before another statement
        $result = null === $this->step ? $this->pdo?->query('SELECT @@auto_increment_increment') : null;
        $this->step ??= $result instanceof \PDOStatement ? (int) $result->fetchColumn() : 1;

        return [$first, $this->step];
    }

    public function returns(string $statement): bool
    {
        return false;
    }

    public function defaults(): string
    {
        return '() VALUES ()';
    }

    /** INSERT IGNORE would hide the other errors, such as a missing entity. */
    /** Any unique key of the table can conflict: the key given is not part of the statement. */
    public function conflict(array $key, ?string $where, array $updated): string
    {
        return [] === $updated
            ? \sprintf('ON DUPLICATE KEY UPDATE "%s" = "%1$s"', $key[0])
            : 'AS "excluded" ON DUPLICATE KEY UPDATE '.implode(', ', array_map(static fn (string $column) => "\"$column\" = \"excluded\".\"$column\"", $updated));
    }

    public function link(string $table, string $column, string $targetColumn, int $count): string
    {
        return \sprintf(
            'INSERT INTO "%s" ("%s", "%s") %s WHERE NOT EXISTS (SELECT 1 FROM "%1$s" l WHERE l."%2$s" = v.a AND l."%3$s" = v.b) ON DUPLICATE KEY UPDATE "%2$s" = "%1$s"."%2$s"',
            $table, $column, $targetColumn, $this->rows($count),
        );
    }

    /** Pairs of parameters as the rows of v (a, b). */
    protected function rows(int $count): string
    {
        return 'SELECT * FROM (VALUES '.implode(', ', array_fill(0, $count, 'ROW(?, ?)')).') AS v (a, b)';
    }

    public function maxParameters(): int
    {
        return 65_535;
    }

    /** The driver keeps the whole result, and gives its rows one by one. */
    public function streams(): bool
    {
        return true;
    }

    public function needsStoredCode(string $feature): void
    {
    }

    /**
     * PDO does not bind the parameters that a procedure changes: they go through variables of the session.
     *
     * @param array<int|string, mixed> $arguments
     *
     * @return array<string, mixed> the OUT and INOUT parameters by name
     */
    public function call(Database $db, string $procedure, array $arguments): array
    {
        $name = Database::identifier($procedure);
        $this->procedures[$name] ??= self::parameters($db, $name);
        $list = $params = $variables = [];
        $position = 0;
        foreach ($this->procedures[$name] as $i => ['mode' => $mode, 'name' => $parameter]) {
            // the arguments without name are the IN and INOUT parameters, in their order
            $key = 'OUT' === $mode || \array_key_exists($parameter, $arguments) ? $parameter : $position++;
            if ('OUT' !== $mode && !\array_key_exists($key, $arguments)) {
                throw new InvalidArgumentException("The procedure $procedure needs a value for \"$parameter\"");
            }
            $value = $this->value($arguments[$key] ?? null);
            unset($arguments[$key]);
            if ('IN' === $mode) {
                $list[] = '?';
                $params[] = $value;
                continue;
            }
            $db->execute("SET @eyrie_$i = ?", [$value]);
            $list[] = $variables[$parameter] = "@eyrie_$i";
        }
        if ([] !== $arguments) {
            throw new InvalidArgumentException(\sprintf('The procedure %s has no parameter for %s', $procedure, implode(', ', array_map(static fn (int|string $key) => \is_int($key) ? 'argument '.($key + 1) : "\"$key\"", array_keys($arguments)))));
        }
        $db->execute(\sprintf('CALL %s(%s)', $name, implode(', ', $list)), $params);

        return [] === $variables ? [] : array_combine(array_keys($variables), $db->fetchAll('SELECT '.implode(', ', $variables), [])[0]);
    }

    /** @return list<array{mode: string, name: string}> */
    private static function parameters(Database $db, string $name): array
    {
        [$schema, $procedure] = str_contains($name, '.') ? explode('.', $name, 2) : [null, $name];
        $rows = $db->fetchAll(
            "SELECT p.PARAMETER_MODE, p.PARAMETER_NAME FROM information_schema.ROUTINES r LEFT JOIN information_schema.PARAMETERS p ON p.SPECIFIC_SCHEMA = r.ROUTINE_SCHEMA AND p.SPECIFIC_NAME = r.SPECIFIC_NAME AND p.ROUTINE_TYPE = 'PROCEDURE'
            WHERE r.ROUTINE_TYPE = 'PROCEDURE' AND r.ROUTINE_SCHEMA = COALESCE(?, DATABASE()) AND r.ROUTINE_NAME = ? ORDER BY p.ORDINAL_POSITION",
            [$schema, $procedure],
        );
        if ([] === $rows) {
            throw new InvalidArgumentException("The procedure $name does not exist");
        }

        return array_values(array_map(static fn (array $row) => ['mode' => (string) $row[0], 'name' => (string) $row[1]], array_filter($rows, static fn (array $row) => null !== $row[0])));
    }
}
