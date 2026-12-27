---
title: Errors and troubleshooting
description: Every exception that Eyrie throws, when it is thrown and what to do, and the solutions to frequent problems.
---

Eyrie fails early and loudly: a closure that cannot be translated, a wrong mapping or a misuse throws an exception with a message that names the class, the property or the line at fault. Nothing is silently evaluated in PHP instead, and nothing is loaded behind your back.

This page lists the exceptions, then the frequent problems with their cause and their fix. The [API reference of the exceptions](../api/exceptions.md) gives their declarations.

## Catching the errors of Eyrie

Every exception of Eyrie implements the `Eyrie\Exception\EyrieException` interface, and extends an exception of PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` or `\PDOException`). Each can be caught by its own class, by the class of PHP that it extends, or all together:

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // one case
} catch (EyrieException $e) {
    // any other exception of Eyrie
} catch (\PDOException $e) {
    // an error of the database, such as a duplicate key
}
```

The errors of the database itself are not wrapped: they are the `\PDOException` of PDO (see [Errors of the database](#errors-of-the-database)), and the `MongoDB\Driver\Exception\Exception` of the extension for the [documents](documents.md). Two exceptions of Eyrie extend `\PDOException` too, `LockNotAvailableException` and `TransactionCancelledException`: put their `catch` before the one of `\PDOException`.

## Exception classes

All the classes are in the `Eyrie\Exception` namespace.

| Exception | Extends | Thrown when | What to do |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | A query closure cannot be translated to SQL, or to MongoDB: when the query first runs, by `toSql()` or `toCommand()`, or by `warm()`. The message gives the expression, its file and its line. | Rewrite the expression with what [the translation supports](translation.md). The [PHPStan rule and `eyrie:lint`](code-tools.md#phpstan) report it before the code runs. |
| `MappingException` | `\LogicException` | The attributes or the types of an entity are invalid, such as a missing primary key, a property type that cannot be stored, a `#[Version]` that is not an `int`, two properties on one column. Thrown when the entity is first used. Also thrown when a column holds a value that cannot be read into its property (not JSON, an incomplete value object). | Fix the entity: the message names the class and the property. See [Property types](types.md) and [Relations](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` or `Tracker::save()` found no row for an entity with a `#[Version]` (changed or deleted since it was loaded), or for an entity with a `#[Tenant]` (row of another tenant, or missing). Its public `$entity` property is the refused entity. | Load the entity again, then apply the change again, or show the conflict. See [Detecting concurrent changes](writes.md#detecting-concurrent-changes). |
| `LockNotAvailableException` | `\PDOException` | A query with `forUpdate(noWait: true)` or `forShare(noWait: true)` met rows locked by another transaction. | Retry later, or tell the user that the rows are being edited. See [Locking rows](queries.md#locking-rows). |
| `TransactionCancelledException` | `\PDOException` | MySQL or MariaDB cancelled the whole transaction after a deadlock: thrown by the statement that hit it, with the SQLSTATE `40001`, and by any statement sent after it in the same transaction. | Run the whole transaction again from its beginning. See [Deadlocks](writes.md#deadlocks-on-mysql-and-mariadb). |
| `WriteConflictException` | `\RuntimeException` | On [MongoDB](documents.md#transactions), another transaction changed the same document: the whole transaction is cancelled. | Run the whole transaction again from its beginning, with documents loaded again. |
| `InvalidCursorException` | `\InvalidArgumentException` | The cursor given to `Query::page()` is malformed, or was built for a query with another order: `The cursor is invalid, or was built for another sort.` | The cursor usually comes from a URL: answer with an HTTP 400, or start again from the first page. |
| `MigrationException` | `\RuntimeException` | A migration cannot be generated or run: a migration that was changed after it was run, a migration not run yet when comparing, a failed statement, a migration with only comments, no entity found. | Read the message: it names the migration and the fix. See [Migrations](migrations.md). |
| `LogicException` | `\LogicException` | A misuse of Eyrie, to fix in the code: a query without its tenant, `forUpdate()` outside of a transaction, reading a reference, an unknown relation, `include()` of a relation that cannot be null whose row belongs to another tenant, a query inside a closure on another copy of the database, `upsert()` on a `#[Version]` entity, a feature that the database does not have. | Fix the code: the message says what is expected. |
| `InvalidArgumentException` | `\InvalidArgumentException` | A value that Eyrie does not accept: an unsupported driver, a parameter of raw SQL that is not a scalar, entities of different classes in one `upsert()`, a target of the wrong class in `link()`, an invalid procedure name, a page size below 1. | Fix the value given: the message names it. |
| `RuntimeException` | `\RuntimeException` | An error of the environment, such as a cache directory that cannot be written. | Fix the environment, such as the permissions of the cache directory. |

## Errors of the database

Eyrie does not check what the database checks. A broken constraint throws the `\PDOException` of PDO, with the SQLSTATE in `getCode()` and the message of the database:

| Problem | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Duplicate primary key or unique value | `23505` | `23000` | `23000` |
| Foreign key that refers to no row, or row still referred to | `23503` | `23000` | `23000` |
| `null` in a `NOT NULL` column | `23502` | `23000` | `23000` |

These SQLSTATE values are defined by each database ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). On MySQL, MariaDB and SQLite, `$e->errorInfo[1]` holds the precise error number of the driver.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // the email is taken
    } else {
        throw $e;
    }
}
```

To avoid the error instead of catching it, [`insertMissing()`](writes.md#inserting-or-updating-by-a-unique-key) leaves the existing rows unchanged.

## Troubleshooting

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

This `\Error` comes from PHP, not from Eyrie. The property was never given a value. Three causes are frequent:

- **A relation that was not loaded.** Eyrie never loads a relation by itself: add it to the query with `include(fn(Order $o) => $o->user)`. See [Loading relations](relations.md#loading-relations).
- **A primary key read before the insert.** A generated id gets its value from `insert()`.
- **A column filled by the database.** A property left uninitialized at insert gets the default value of its column in the row, but stays uninitialized in the object. Give it a value in PHP, mark it `#[Generated]` to read it back, or load the entity again.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

PHP only tells the line of a closure, not its column. When two queries on one line have closures with the same operator, parameters and variables, Eyrie cannot tell which one runs. Put each call of the query on its own line, or let the [PHP-CS-Fixer or Rector rule](code-tools.md#php-cs-fixer) do it.

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

An `Eyrie\Exception\LogicException`. The entity has a `#[Tenant]`, and the database was not told which tenant to read or write. Use the copy returned by `$db->forTenant($customer)`, or `$db->allTenants()` for administration and commands. See [Tenants](soft-delete-and-tenants.md#tenants).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

An `Eyrie\Exception\LogicException`, also for `forShare()`. A lock lasts until the end of the transaction: outside of one, it would end with the statement. Run the query, and the writes that rely on the lock, inside [`$db->transaction()`](writes.md#transactions).

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

An `Eyrie\Exception\LogicException`. The object comes from [`$db->reference()`](writes.md#referring-to-an-entity-without-loading-it), which only knows the primary key. Load the entity with a query when you need its other properties.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

An `Eyrie\Exception\LogicException`. The entity was given to `update()`, `delete()` or as a relation before it was inserted. Insert it first, or in the same `insert()` call as the entities that refer to it.

### A foreign key became NULL after update()

No error is thrown. The entity was read with `include()` from a database with a [filter](queries.md#filters-for-every-query) or a [tenant](soft-delete-and-tenants.md#tenants) that hides the related entity, so its property is `null`. Then a **copy** of it was updated: a `clone`, or an entity taken back from a session, a cache or a queue. Eyrie only protects the foreign key of the object that the query returned.

Write the copy with [`$db->track($copy)`](queries.md#updating-a-copy-of-an-entity-with-a-hidden-relation), which only writes the columns that changed.

### Queries that do not match the code after a deployment

After a deployment or an upgrade of Eyrie, queries fail with an unknown column, or do not see a change of an entity. In production (`autoReload` set to `false`, as the bridges do out of debug), a translated closure is read from the cache directory without checking its source file. A cache left from the previous version keeps the previous SQL.

Clear the cache directory on every deployment, then warm it: `bin/console cache:clear` with Symfony, `php artisan optimize:clear` then `php artisan optimize` with Laravel, or delete the directory given to `new Database()` and call [`$db->warm()`](runtimes.md#warming-up-the-cache).

### "Cannot write in the cache directory"

An `Eyrie\Exception\RuntimeException`. The user that runs PHP cannot create files in the cache directory given to `new Database()`. Fix its permissions, or choose another directory.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` looks for an `eyrie.php` file in the current directory, which must `return` a `Migrations` object. Run the command from the root of the project, and check that the file ends with `return new Migrations(...)`. See [Without a framework](migrations.md#without-a-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

An `Eyrie\Exception\LogicException`, on MySQL and MariaDB. Add `charset=utf8mb4` to the DSN: `mysql:host=localhost;dbname=app;charset=utf8mb4`. The URLs of the Symfony and Laravel bridges add it already. See [MySQL and MariaDB](mysql.md).

### "The connection uses the driver ..."

Eyrie chose its SQL dialect for one database, and the connection is another one. Two messages:

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

An `Eyrie\Exception\InvalidArgumentException` from the constructor: a `\PDO` was given with a `driver:` argument that differs from it. Remove the argument, since the driver is read from the connection.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

An `Eyrie\Exception\LogicException` on the first statement: the connection is opened by a closure, and the `driver:` argument is missing (it defaults to `pgsql`) or wrong. Give the driver of the connection: `pgsql`, `mysql`, `mariadb` or `sqlite`. For a MariaDB server, the driver is `mariadb`, not `mysql`.

### Deadlocks on MySQL and MariaDB

A statement throws an `Eyrie\Exception\TransactionCancelledException`, whose SQLSTATE is `40001`: `The database cancelled the transaction after a deadlock: run it again from its beginning`. MySQL and MariaDB rolled back the whole transaction. Catch the error outside of `$db->transaction()`, and run the whole transaction again: see [the retry example](writes.md#deadlocks-on-mysql-and-mariadb). Locking the rows in the same order in every transaction makes deadlocks rarer.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
