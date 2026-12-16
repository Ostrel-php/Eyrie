<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Country;
use App\User;
use Eyrie\Database;

/** A worker keeps its connection for hours: the server may close it in the meantime. */
final class LostConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        self::isSqlite() && self::markTestSkipped('SQLite has no server');
        self::isMysql() && self::database(); // its tables and rows
    }

    public function testConnectionIsOpenedByTheFirstStatement(): void
    {
        $opened = 0;
        $database = new Database(static function () use (&$opened): \PDO {
            ++$opened;

            return self::connect();
        }, self::cacheDir(), driver: self::driver());
        $database->from(User::class)->where(static fn (User $u) => $u->age > 30)->toSql();
        self::assertSame(0, $opened, 'the SQL is translated without a database');

        usleep(1_100_000);
        $database->from(User::class)->count();
        $database->transaction(static fn (Database $db) => $db->from(User::class)->count());
        self::assertSame(1, $opened);
    }

    public function testAPersistentConnectionIsResetAndChecked(): void
    {
        $persistent = static fn () => new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'), [\PDO::ATTR_PERSISTENT => true]);
        $first = new Database($persistent, self::cacheDir(), driver: self::driver());
        $backend = self::pid($first);
        $first->pdo->exec(self::isMysql() ? "SET time_zone = '+09:00'" : "SET TIME ZONE 'Asia/Tokyo'; CREATE TEMP TABLE leaked (id INT)");
        unset($first);

        // as the next request of the same php-fpm process
        $second = new Database($persistent, self::cacheDir(), driver: self::driver());
        self::assertSame($backend, self::pid($second), 'the connection is kept');
        self::assertNotContains($second->fetchAll(self::isMysql() ? 'SELECT @@time_zone' : 'SHOW TIME ZONE', [])[0][0], ['Asia/Tokyo', '+09:00'], 'not its settings');
        self::isMysql() || self::assertNull($second->fetchAll("SELECT to_regclass('leaked')::text", [])[0][0]);

        self::terminate($second);
        unset($second);
        $third = new Database($persistent, self::cacheDir(), driver: self::driver());
        self::assertSame(5, $third->from(User::class)->count(), 'a connection lost between two requests is opened again');
        self::assertNotSame($backend, self::pid($third));

        self::terminate($third);
        usleep(1_100_000);
        self::assertSame(5, $third->from(User::class)->count(), 'or during a request');
    }

    public function testTheSessionOfAGivenConnectionIsKept(): void
    {
        self::needsPostgres('Eyrie sets the session of MySQL');
        $pdo = new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'), [\PDO::ATTR_PERSISTENT => true]);
        $pdo->exec("SET TIME ZONE 'Asia/Tokyo'");
        self::assertSame([['Asia/Tokyo']], new Database($pdo, self::cacheDir())->fetchAll('SHOW TIME ZONE', []));
        $pdo->exec('DISCARD ALL');
    }

    public function testIdleConnectionIsOpenedAgain(): void
    {
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        self::terminate($database);
        usleep(1_100_000);

        self::assertSame(5, $database->from(User::class)->count());
    }

    public function testTransactionStartsOnANewConnection(): void
    {
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        self::terminate($database);
        usleep(1_100_000);

        self::assertSame(5, $database->transaction(static fn (Database $db) => $db->from(User::class)->count()));
        self::assertFalse($database->pdo->inTransaction());
    }

    public function testConnectionIsOpenedAgainAfterAFailure(): void
    {
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        self::terminate($database);

        self::assertFails($database);
        self::assertSame(5, $database->from(User::class)->count());
    }

    public function testTransactionNeverContinuesOnANewConnection(): void
    {
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        try {
            $database->transaction(static function (Database $db): void {
                $db->insert(new Country('FR', 'France'));
                self::terminate($db);
                self::assertFails($db);
                $db->insert(new Country('IT', 'Italy')); // would be committed alone on a new connection
            });
            self::fail('The transaction is lost with its connection');
        } catch (\PDOException $e) {
            self::assertStringContainsString('server', $e->getMessage(), 'the cause, not the failure of the rollback');
        }

        self::assertSame(3, $database->from(Country::class)->count());
    }

    public function testTransactionOpenedOnThePdoIsNotReplaced(): void
    {
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        $database->pdo->beginTransaction();
        self::terminate($database);
        usleep(1_100_000);

        self::assertFails($database);
    }

    public function testAbortedTransactionKeepsItsConnection(): void
    {
        self::needsPostgres('only PostgreSQL rejects every statement after an error');
        $database = new Database(self::connect(...), self::cacheDir(), driver: self::driver());
        $pdo = $database->pdo;
        $pdo->beginTransaction();
        foreach (['SELECT unknown_column', 'SELECT 1'] as $sql) {
            try {
                $database->fetchAll($sql, []);
                self::fail('PostgreSQL rejects every statement after an error in a transaction');
            } catch (\PDOException) {
                self::assertSame($pdo, $database->pdo);
            }
        }
        $pdo->rollBack();

        self::assertSame(5, $database->from(User::class)->count());
        self::assertSame($pdo, $database->pdo);
    }

    public function testGivenPdoIsNeverReplaced(): void
    {
        $database = self::db(self::connect());
        self::terminate($database);

        self::assertFails($database);
        self::assertFails($database);
    }

    private static function assertFails(Database $database): void
    {
        try {
            $database->from(User::class)->count();
            self::fail('The connection should be lost');
        } catch (\PDOException $e) {
            self::assertStringContainsString('server', $e->getMessage());
        }
    }

    private static function terminate(Database $database): void
    {
        $pid = self::pid($database);
        if (self::isMysql()) {
            self::connect()->exec("KILL $pid");
            usleep(50_000); // it does not wait for the end of the connection
        } else {
            self::connect()->prepare('SELECT pg_terminate_backend(?, 5000)')->execute([$pid]);
        }
    }

    private static function driver(): string
    {
        return self::isMariadb() ? 'mariadb' : (self::isMysql() ? 'mysql' : 'pgsql');
    }

    private static function pid(Database $database): int
    {
        return (int) $database->fetchAll(self::isMysql() ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()', [])[0][0];
    }

    private static function connect(): \PDO
    {
        return new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'));
    }
}
