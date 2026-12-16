<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge;

use Eyrie\Bridge\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionFactoryTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        $path = sys_get_temp_dir().'/eyrie é.db';
        yield 'memory, as for Doctrine' => ['sqlite:///:memory:', ''];
        yield 'memory, as for PDO' => ['sqlite::memory:', ''];
        yield 'absolute path, as for Doctrine' => ['sqlite:///'.rawurlencode($path).'?charset=utf8', $path];
        yield 'absolute path, as for PDO' => ['sqlite:'.$path, $path];
    }

    #[DataProvider('urls')]
    public function testSqliteUrls(string $url, string $path): void
    {
        self::assertSame('sqlite', ConnectionFactory::driver($url));
        $pdo = ConnectionFactory::fromUrl($url);
        self::assertInstanceOf(\Pdo\Sqlite::class, $pdo);
        $pdo->exec('CREATE TABLE t (id INTEGER)');
        $statement = $pdo->query('SELECT file FROM pragma_database_list');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        self::assertSame($path, $statement->fetchColumn());
        if ('' !== $path) {
            unlink($path);
        }
    }

    public function testTheDriverComesFromTheUrl(): void
    {
        self::assertSame(['pgsql', 'mysql', 'mariadb', 'mariadb', 'mysql'], array_map(ConnectionFactory::driver(...), [
            'postgresql://app@db/app?serverVersion=18', 'mysql://app@db/app?serverVersion=8.4.13&charset=utf8mb4', 'mariadb://app@db/app',
            'mysql://app@db/app?charset=utf8mb4&serverVersion=10.11.2-MariaDB', 'mysql://mariadb@db/mariadb?serverVersion=9.7',
        ]));
    }

    public function testAnotherDatabaseIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Eyrie supports PostgreSQL, MySQL, MariaDB and SQLite');
        ConnectionFactory::fromUrl('oracle://root@localhost/app');
    }
}
