<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\QueryLogger;
use Eyrie\Schema\EntitySchema;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected static function cacheDir(): string
    {
        return sys_get_temp_dir().'/eyrie-tests-'.getmypid();
    }

    /** Placeholder database: translation tests run nothing. */
    protected static function db(?\PDO $pdo = null): Database
    {
        return new Database($pdo ?? static fn () => throw new \LogicException('A translation test does not connect'), static::cacheDir());
    }

    /** The integration tests run on the database of DB_DSN: PostgreSQL, or SQLite with the same tables and rows. */
    protected static function isSqlite(): bool
    {
        return str_starts_with((string) getenv('DB_DSN'), 'sqlite:');
    }

    protected static function isPostgres(): bool
    {
        return str_starts_with((string) getenv('DB_DSN'), 'pgsql:');
    }

    /** MySQL or MariaDB. */
    protected static function isMysql(): bool
    {
        return str_starts_with((string) getenv('DB_DSN'), 'mysql:');
    }

    protected static function isMariadb(): bool
    {
        return self::isMysql() && str_contains((string) getenv('DB_DSN'), 'host=mariadb');
    }

    private static function connection(): \PDO
    {
        if (false === $dsn = getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }

        return \PDO::connect($dsn, getenv('DB_USER') ?: null, getenv('DB_PASSWORD') ?: null, self::isMysql() ? [\Pdo\Mysql::ATTR_FOUND_ROWS => true] : []);
    }

    /**
     * Creates the tables of entities for a test, which rolls its transaction back. On MySQL, they are created again by
     * another connection: this one would commit.
     */
    protected static function tables(Database $database, string ...$paths): void
    {
        if (!self::isMysql()) {
            $database->createTables($paths);

            return;
        }
        $other = new Database(self::connection(), static::cacheDir());
        $other->pdo->exec('SET SESSION foreign_key_checks = 0');
        foreach (array_keys(EntitySchema::fromPaths($paths)) as $table) {
            $other->pdo->exec("DROP TABLE IF EXISTS `$table`");
        }
        $other->createTables($paths);
    }

    /** The database of the bridges: the one of the tests, or PostgreSQL when it is in memory. */
    protected static function url(): string
    {
        return self::isMysql() ? \sprintf(self::isMariadb() ? 'mysql://%s:%s@mariadb/eyrie?serverVersion=11.8.10-MariaDB&charset=utf8mb4' : 'mysql://%s:%s@mysql/eyrie?serverVersion=8.4', getenv('DB_USER'), getenv('DB_PASSWORD')) : \sprintf('postgresql://%s:%s@db:5432/eyrie', getenv('DB_USER') ?: 'eyrie', getenv('DB_PASSWORD') ?: 'eyrie');
    }

    /** Closes the connection on the side of the server. */
    protected static function disconnect(Database $database): void
    {
        try {
            $database->fetchAll(self::isMysql() ? 'KILL CONNECTION_ID()' : 'SELECT pg_terminate_backend(pg_backend_pid())', []);
        } catch (\PDOException) {
        }
    }

    /** Whether the tables and the rows of the application are in MySQL, for every test of the process. */
    private static bool $isFilled = false;

    /** @param bool $seeded with the rows of docker/postgres/init.sql */
    protected static function database(?QueryLogger $logger = null, bool $seeded = true): Database
    {
        $database = new Database(self::connection(), static::cacheDir(), logger: $logger);
        if ($seeded && (self::isSqlite() || (self::isMysql() && !self::$isFilled))) {
            self::tables($database, \dirname(__DIR__).'/app');
            self::$isFilled = true;
            preg_match_all('/^INSERT INTO .*?;$/ms', (string) file_get_contents(\dirname(__DIR__).'/docker/postgres/init.sql'), $rows);
            // the dates as Eyrie stores them
            $date = self::isSqlite() ? "'$1.000000+00:00'" : "'$1'";
            foreach ($rows[0] as $sql) {
                $database->pdo->exec((string) preg_replace("/'(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\+00'/", $date, $sql));
            }
        }

        return $database;
    }

    protected static function needsPostgres(string $reason = 'PostgreSQL only'): void
    {
        if (!self::isPostgres()) {
            self::markTestSkipped($reason);
        }
    }

    public static function tearDownAfterClass(): void
    {
        array_map(unlink(...), glob(static::cacheDir().'/*') ?: []);
        @rmdir(static::cacheDir());
    }
}
