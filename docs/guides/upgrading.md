---
title: Upgrading
description: "What to do after each update of Eyrie, and the changes to check when upgrading from 0.12 or 1.0."
---

This page tells what to do after updating Eyrie, and lists the changes that may require a change in your code. The [changelog][changelog] lists every change of every version.

## After each update

1. **Read the changelog** of every version between yours and the new one. The changes that may break your code are under "Changed" and "Removed", with the change to make.
2. **Clear and warm up the cache** of the translated queries. The format of the compiled files may change in any version, and a new version may translate a closure differently.
   - Symfony: `bin/console cache:clear`, which also warms up the cache.
   - Laravel: `php artisan optimize:clear`, then `php artisan optimize`.
   - Without a framework: delete the files of the cache directory, then call `$db->warm()`: see [Cache and runtimes](runtimes.md#without-a-framework).
3. **Check the queries and the schema** in CI: `eyrie:lint` (Symfony) or `eyrie:warm` (Laravel), then `eyrie:schema:check`. A new version may index or type a column differently: when `eyrie:schema:check` fails, generate a migration and review it. See [Migrations](migrations.md).

## Compatibility rules

The public API is what the documentation describes, listed in [ADR 0014][adr-0014]. The classes and methods marked `@internal` are not part of it, nor the generated SQL, the content of the cache directory, the profiler panel and the error messages.

- **Before 1.0,** a minor version could break the public API. Each break is listed in the changelog under "Changed" or "Removed".
- **From 1.0,** a minor or patch version breaks nothing, apart from a query that ignored a tenant or a filter without a word: it may throw instead. A feature is deprecated for at least one minor version before it is removed in a major version, and each major version comes with an `UPGRADE-x.0.md` file.
- **The [document mapper](documents.md) is an exception:** it is experimental, and may change in a minor version.

Require `ostrel-php/eyrie:^1.0`: Composer then accepts every 1.x version, and no break.

## From 1.0 to 1.1

Two queries ran in 1.0 while they ignored a tenant or a filter. They now throw an `Eyrie\Exception\LogicException`:

- **An entity with a `#[Tenant]` read through a join inside a subquery,** such as `array_any($p->comments, fn(Comment $c) => $c->author->name === $name)`, on a database without tenant: it read the rows of every tenant. Use the copy of `forTenant()`, or `allTenants()` when this is what you want.
- **A query inside a closure that starts from another copy of the database,** with a filter or a tenant that the query around it does not have: they were not applied. Start both queries from the same copy.

In Symfony, a controller argument typed with an entity is now resolved by Eyrie. A resolver of your own still comes first when the route has an `id`. When the route names the argument, such as `/posts/{post}`, give yours a priority above 110, or put `#[MapEntity(disabled: true)]` on the argument: see [Entities in controllers](symfony.md#entities-in-controllers).

The generated SQL of `Query::count()` no longer sorts, and a query that threw because of a filter on another entity now runs: see [Filters for every query](queries.md#filters-for-every-query).

## From 0.12 to 1.0

These changes are part of 1.0.0. `UPGRADE-1.0.md`, at the root of the repository, sums them up.

### Exceptions

Every exception that Eyrie throws now implements `Eyrie\Exception\EyrieException`. The misuses throw `Eyrie\Exception\LogicException` or `Eyrie\Exception\InvalidArgumentException`, which extend `\LogicException` and `\InvalidArgumentException`.

- **Existing `catch` blocks still work:** `catch (\LogicException $e)` and `catch (\InvalidArgumentException $e)` still catch these exceptions.
- **`catch (EyrieException $e)`** now catches every exception of Eyrie. It does not catch the errors of PDO and of the database, which stay `\PDOException`.
- **A deadlock that cancels a transaction on MySQL** throws `Eyrie\Exception\TransactionCancelledException`, which extends `\PDOException`.

See [Errors](errors.md) and the [API reference](../api/exceptions.md).

### Driver given to `new Database()`

`new Database()` now throws `Eyrie\Exception\InvalidArgumentException` when its `driver` differs from the one of a `PDO` object given as is. The argument was ignored.

```php
use Eyrie\Database;

// throws now: the connection is PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// with a PDO object, leave the driver out: it is read from the connection
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

With a closure, nothing changes: the driver is still `pgsql` by default, and a closure that opens a connection of another driver throws `Eyrie\Exception\LogicException` at the first statement.

### Writes of several entities in a transaction

`insert()`, `update()`, `delete()`, `softDelete()` and `restore()` given several entities, and `Tracker::save()`, run in a transaction: all the entities are written, or none. Before, on PostgreSQL and MySQL, a failure in a later statement could leave a part of the entities written.

- Code that caught the error to keep the entities already written must now write them one call at a time.
- Inside your own `$db->transaction()`, the writes use a savepoint: the behaviour of your transaction does not change.

See [Writing](writes.md#transactions).

### Internal constructors

The constructors of `Query` and `Tracker`, and `UntranslatableExpression::at()`, are internal. Create a query with `$db->from()` and a tracker with `$db->track()`. Code that called `new Query(...)` or `new Tracker(...)` must use these methods.

### `wherePath()` with an unknown operator

`wherePath()` with an operator that does not exist throws `Eyrie\Exception\InvalidArgumentException`. It threw an `\UnhandledMatchError`. Replace a `catch (\UnhandledMatchError $e)` around it, if you have one.

## Within 0.12

0.12.0 and 0.12.1 are withdrawn: their tags pointed to commits that were removed from the history. 0.12.2 holds the same code as 0.12.1. Require `~0.12.2`.

From 0.11, the 0.12 versions changed these behaviours:

- **`upsert()` and `insertMissing()` refuse an entity with `#[SoftDelete]`,** whose deleted row would match the key. A call with one entity runs in a transaction too.
- **Tenants:** the joins of `orderByPath()`, `wherePath()`, filters and filtered `include()` have the condition of the tenant. `orderByPath()` or `wherePath()` through a filtered entity throws, as a closure does. `link()` and `unlink()` refuse an entity or a target of another tenant.
- **MySQL and MariaDB:** `update()` of an unchanged entity with a `#[Tenant]` no longer throws `Eyrie\Exception\StaleEntityException` on a connection opened without `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** is internal, like its class: only its `stats` may be read.
- **The compiled closures changed:** clear and warm up the cache on deployment.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
