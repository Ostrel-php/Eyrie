---
title: SQLite
description: "Run Eyrie on SQLite, for a small application or for tests without a server."
---

Eyrie runs on SQLite 3.40 or later, with the `pdo_sqlite` extension. The entities and the closures are the same as on PostgreSQL, and mean the same:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

When a closure opens the connection, name the driver:

```php
$db = new Database(fn() => \PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Without `driver: 'sqlite'`, the closure is read as a PostgreSQL connection, and the first statement throws `Eyrie\Exception\LogicException`. Build the path of the file from `__DIR__`: a relative path such as `sqlite:app.db` is resolved from the current working directory of the process, which differs between a web request, a command and a test.

In a framework, the driver comes from the configuration: a `sqlite:///%kernel.project_dir%/var/app.db` URL for [Symfony](symfony.md), a `sqlite` connection for [Laravel](laravel.md). A URL with three slashes holds a relative path, and one with four slashes an absolute path: see [Connection URLs](configuration.md#connection-urls).

## Tests without a server

`createTables()` creates the tables of the entities, without migrations. It works on PostgreSQL, MySQL and MariaDB too. It throws `Eyrie\Exception\LogicException` when no entity is found in the given paths:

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

In Symfony, set the URL of the test environment:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

A database in memory ends with its connection. The test client of Symfony opens a new one for each request: call `$client->disableReboot()`, or use a file.

These tests are a fast first step. Keep some on the database of production, as the next section tells. [Testing](testing.md) describes the other options, such as a transaction rolled back after each test.

## What differs from PostgreSQL

- **Functions:** what SQLite lacks is done by PHP, called from the query: `mb_strtolower()`, `format()`, `modify()`. Such a condition does not use an index.
- **`#[SqlFunction]`:** the query runs the PHP body of the [function](database.md#functions-in-closures), and not the one of the database. A body that throws makes the query fail.
- **Dates** are texts in UTC, `2026-12-16 10:00:00.000000+00:00`, so that they sort in the order of time. Write them in this way if you insert rows without Eyrie.
- **`NUMERIC` columns** are floating point numbers: store an exact amount as an `int` of cents.
- **Sizes** are not checked: a `VARCHAR(50)` accepts a longer text.
- **Sorts of texts** follow the codes of the characters, as in PHP, and not the alphabet of a language.
- **A division by zero** gives `null`, where PostgreSQL throws.
- **`forUpdate()` and `forShare()`** have no effect: a single connection writes at a time, and a transaction that read a value changed since cannot write. `skipLocked: true` and `noWait: true` throw.
- **`insert()`** runs a statement for each entity, in a transaction: about 50 ms for 1,000 entities.

SQLite has no stored code. The [triggers](database.md), the procedures, the functions returning rows, `#[Generated]` without expression and the `using` option of an index are refused.

## Changing the tables

The [migrations](migrations.md) are generated and checked as on PostgreSQL. SQLite cannot change most columns: the migration creates the table under another name, copies its rows, then replaces the previous one. The columns, indexes, triggers and foreign keys that the entity does not know are kept.

- **`-- eyrie: foreign-keys-off`,** at the start of such a file, disables the foreign keys while it runs. Otherwise, SQLite would delete the rows that refer to the table. They are checked at the end: a row that refers to nothing cancels the migration. Keep this line, and add it to your own files that drop a table.
- **A constraint that Eyrie did not write,** such as a `CHECK` without a [`#[Check]`](migrations.md#check-constraints), is reported, and the statements stay in a comment: complete them.
- **The tables of another tool,** such as [Doctrine](doctrine.md), are converted in the same way. Their dates are read in the time zone of PHP.
