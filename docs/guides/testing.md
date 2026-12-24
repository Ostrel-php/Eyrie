---
title: Testing
description: "Create the tables in tests, isolate each test in a transaction, run fast tests on SQLite, and assert the SQL and the number of statements."
---

This page shows how to test code that uses Eyrie: creating the tables, keeping the tests independent, choosing the database, and checking the SQL that a query sends. The examples use [PHPUnit][phpunit].

## Creating the tables

A test database does not need migrations. `createTables()` creates the tables, indexes and foreign keys of the entities found in the given files or directories, on PostgreSQL, MySQL, MariaDB and SQLite:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **It needs an empty database.** It creates every table without checking what exists: a table that is already there makes the database throw a `\PDOException`.
- **It throws `Eyrie\Exception\LogicException` when no entity is found** in the given paths, for example after a typo in the directory.
- **It does not create the functions of the database.** On PostgreSQL, MySQL and MariaDB, an entity with a [`#[Trigger]`](database.md#triggers) makes it throw `Eyrie\Exception\LogicException`: run the [migrations](migrations.md) instead, with `$migrations->run()`. SQLite has no triggers.
- **On MySQL and MariaDB, it cannot run in a transaction:** the database commits the transaction when a table is created, so `createTables()` throws `Eyrie\Exception\LogicException` when one is open. Create the tables before starting the transaction of the test.

To test the migrations themselves, run them instead of `createTables()`: `$migrations->run()` creates the same tables from the files of the migrations directory, and `$migrations->check()` returns `[]` when the database matches the entities. See [Migrations](migrations.md#from-php).

## Rolling back each test

Creating the tables for each test is slow on a database server. Create them once, then run each test in a transaction that is rolled back in `tearDown()`: every test starts from the same data, and nothing is left in the database. The tests of Eyrie itself use this pattern:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // the tables are created by the migrations once, before the test suite, or here:
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // the data of the test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **The transaction is opened on the `PDO` object,** through `$db->pdo`. Eyrie sees that a transaction is open: `$db->transaction()`, and the writes of several entities, which run in a transaction, use a savepoint inside it. Their behaviour is the same as in production, and everything is still rolled back at the end.
- **On MySQL and MariaDB,** a `CREATE` or `ALTER` statement commits the transaction. Create the tables before it, not during the test.
- **A test that runs its own connection,** such as a second process or a second `PDO` object, does not see the rows of the open transaction.

## SQLite in memory

A database in memory needs no server, and each connection starts empty: it is the fastest way to test the code that builds the queries.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

SQLite gives the same results as the other databases for the queries that it supports, but not for everything: no stored functions or triggers, other rules for sizes, numbers and locks. Use it as a first level, and keep tests on the database of production. [SQLite](sqlite.md#what-differs-from-postgresql) lists the differences.

### In a Symfony application

Set the URL of the test environment:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

A database in memory ends with its connection. The test client of Symfony boots a new kernel for each request, with a new connection, and the tables are lost: call `$client->disableReboot()`, or use a file, such as `sqlite:///%kernel.project_dir%/var/test.db`.

## Checking the SQL of a query

`toSql()` translates a query without running it, and returns the SQL and its parameters. No connection is needed:

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

The tenant, the filters and the condition of `#[SoftDelete]` are part of the SQL, which makes `toSql()` useful to check that a query is limited to its tenant. The exact SQL that Eyrie generates may change in any version: assert the parts that matter rather than the whole statement. See the [API reference](../api/query.md#tosql).

## Counting the statements

A [`QueryLogger`](../api/extension.md#querylogger) receives every statement that succeeded. A logger that keeps them checks how many statements a piece of code sends, for example that an `include()` loads a relation without one statement per entity (the "N+1" problem):

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // the orders and their customers, with a join
```

## Translation errors

A closure that cannot be translated throws `Eyrie\Exception\UntranslatableExpression` when the query first runs. To find them all without running every query, run `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) or the PHPStan rule in CI: see [Code quality tools](code-tools.md) and [Cache and runtimes](runtimes.md#warming-up-the-cache).

[phpunit]: https://phpunit.de
