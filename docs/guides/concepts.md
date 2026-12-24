---
title: How Eyrie works
description: How Eyrie translates closures, caches them, runs queries, writes entities, loads relations and handles the connection.
---

This page explains the ideas behind Eyrie in one place. The other guides rely on them: read it once, then come back when a behaviour surprises you.

## Closures are translated, never executed

A query is built from closures, such as `fn(User $u) => $u->age >= $min`. Eyrie never calls them. It reads the source file of each closure, parses its code, and translates the expression to SQL:

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

/** @var Database $db */
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toList();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   parameters: [18]
```

The `User` entity and the `UserStatus` enum are defined in [Getting started](../getting-started.md#mapping-an-entity).

- The parts of the expression that read the entity (`$u->age`) become SQL.
- The parts that do not (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, a constant) are computed in PHP when the query runs, and sent as parameters. A value is never written into the SQL, so the translated SQL does not change from one call to the next.
- An expression that has no SQL equivalent, such as a call to a method of the entity, throws an `Eyrie\Exception\UntranslatableExpression`, with the expression, its file and its line. Nothing is evaluated in memory instead: a query either runs in the database, or fails.

The [Translation rules](translation.md) list the operators and functions that a closure can use.

### When the translation happens

Building a query (`where()`, `orderBy()`, `select()`...) only stores the closures. They are translated:

- when the query first runs, or when `toSql()` is called on it;
- in advance, by `Database::warm()`, which the Symfony bundle runs on `cache:warmup` and the Laravel service provider on `php artisan optimize` (see [Cache and runtimes](runtimes.md#warming-up-the-cache));
- without running the application, by the [PHPStan rule](code-tools.md#phpstan) and by the `eyrie:lint` command of the Symfony bundle.

Run one of the last two in CI: an untranslatable closure is then found before production.

## The cache

Translating a closure means parsing its source file: a few milliseconds. Eyrie does it once per closure, then keeps the result:

- in memory, for the life of the process (worker mode reuses it for every request);
- as one PHP file per closure in the cache directory given to `Database`, read through opcache by every php-fpm process.

A closure is identified by its place in the source code: its file and its lines. PHP only gives the line of a closure, so two queries on the same line cannot always be told apart. Put them on separate lines, or let [PHP-CS-Fixer or Rector](code-tools.md) do it ([limits](translation.md#errors)).

With `autoReload: true` (the default), Eyrie checks the modification date of the source file, and translates a closure again when its file changed. In production, set `autoReload: false`, clear the cache directory on each deployment, then warm it up. The [Cache and runtimes](runtimes.md) guide gives the details for each runtime.

## Queries run only on a terminal method

Each operator returns a new `Query` and leaves the original unchanged: a query can be stored, passed around and extended without side effects.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active is unchanged
```

Nothing is sent to the database until a terminal method is called:

| Terminal method | Runs |
|---|---|
| `toList()`, `first()` | a `SELECT` of the rows, or of the first one (`null` when there is none) |
| `foreach ($query as $row)` | a `SELECT` read by batches of 1,000 rows |
| `count()`, `any()` | a `SELECT COUNT(*)`, or a `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | an aggregate |
| `page()` | a page of rows, with the cursors of the next and previous pages |
| `delete()`, `update()`, `softDelete()` | one set-based `DELETE` or `UPDATE`, without loading the rows |
| `groupBy(...)->toList()`, `->first()`, `->count()` | a `GROUP BY` query |

`toSql()` translates the query and returns its SQL and parameters, without running it. Each terminal method runs the query again: the results are not cached. The [API reference](../api/query.md) describes every method.

## Writes are explicit

Eyrie has no unit of work: loading an entity does not track it, and there is no `flush()`. Each write method runs its statements when it is called, and only for the entities it receives:

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` and `restore()` take one or several entities. With several, their statements run in one transaction: every entity is written, or none. `upsert()` always runs in a transaction.
- `transaction()` groups your own calls: committed when the closure returns, rolled back when it throws. On MySQL and MariaDB, a deadlock throws an `Eyrie\Exception\TransactionCancelledException`: run the whole closure again.
- Change tracking is opt-in: `$db->track($user)` takes a snapshot, and `save()` on the returned `Tracker` writes only the columns changed since, in one transaction.

The [Writing data](writes.md) guide covers every write.

## Relations are loaded explicitly

Eyrie never loads a relation by itself: there is no lazy loading, so no hidden query runs per entity (the "N+1" problem). A query loads the relations named by `include()`:

```php
// Order has a many-to-one relation $user, mapped as in the Relations guide
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

A relation that was not loaded stays uninitialized, and reading it throws an `Error` of PHP ("must not be accessed before initialization"). The fix is to add the relation to `include()`. See [Loading relations](relations.md#loading-relations).

## Copies of the database

Some methods of `Database` return a copy, and leave the original unchanged:

- `filtered(...$filters)` adds the conditions of `Eyrie\Filter` objects to every query of the copy ([Filters for every query](queries.md#filters-for-every-query));
- `forTenant($tenant)` reads and writes only the rows of one tenant, and `allTenants()` the rows of every tenant ([Soft delete and tenants](soft-delete-and-tenants.md)).

A copy shares the connection, the cache and the state of the transaction with the original: a write through the copy, inside `$db->transaction()`, is part of that transaction.

## The connection

`Database` receives either a `\PDO` object, or a closure that returns one:

- A `\PDO` object is used as it is, and never replaced.
- A closure is called by the first statement, so creating the `Database` object does not need the database. In a long-running worker, Eyrie checks the connection before a statement that follows a second of inactivity or an error, and calls the closure again when the connection was lost. A statement is never run twice, and a transaction never continues on another connection: the statement that lost its connection throws its `\PDOException`.

With a closure, give the `driver` argument when the database is not PostgreSQL, as the connection is not open yet to tell. Errors of the database are thrown as `\PDOException`; the errors of Eyrie implement `Eyrie\Exception\EyrieException` ([Errors and troubleshooting](errors.md)).
