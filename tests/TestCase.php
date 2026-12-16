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

    /** @param bool $seeded with the rows of docker/postgres/init.sql */
    protected static function database(?QueryLogger $logger = null, bool $seeded = true): Database
    {
        if (false === $dsn = getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $database = new Database(new \PDO($dsn, getenv('DB_USER') ?: null, getenv('DB_PASSWORD') ?: null), static::cacheDir(), logger: $logger);
        if ($seeded && self::isSqlite()) {
            $database->createTables([\dirname(__DIR__).'/app']);
            preg_match_all('/^INSERT INTO .*?;$/ms', (string) file_get_contents(\dirname(__DIR__).'/docker/postgres/init.sql'), $rows);
            // the dates as Eyrie stores them: their order is the one of the texts
            $database->pdo->exec((string) preg_replace("/'(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\+00'/", "'$1.000000+00:00'", implode("\n", $rows[0])));
        }

        return $database;
    }

    protected static function needsPostgres(string $reason = 'PostgreSQL only'): void
    {
        if (!str_starts_with((string) getenv('DB_DSN'), 'pgsql:')) {
            self::markTestSkipped($reason);
        }
    }

    public static function tearDownAfterClass(): void
    {
        array_map(unlink(...), glob(static::cacheDir().'/*') ?: []);
        @rmdir(static::cacheDir());
    }
}
