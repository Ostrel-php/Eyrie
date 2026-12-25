# ADR 0027: Conditions applied to every query (tenants, soft delete)

- **Status:** Accepted
- **Date:** 2026-12-24
- **Version:** 0.12.0

## Context

Two needs come back in most applications:

- **Tenants:** an application shared by several customers keeps their rows in the same tables, with a `tenant_id` column. A query that forgets the condition shows the data of another customer.
- **Soft delete:** a row is marked with `deleted_at` instead of being deleted, and must disappear from the reads.

Doctrine answers both with [SQL filters][doctrine-filters]: a class adds SQL to the condition of every query of an entity, enabled and given its parameters on the entity manager.

Three constraints of Eyrie apply:

- **Explicit SQL** ([ADR 0001](0001-positioning.md)): a query runs what its code says.
- **Worker mode** ([ADR 0005](0005-runtimes.md)): `Database` is created once per worker and serves every request. A tenant stored in it would pass from one request to the next.
- **Cache** ([ADR 0004](0004-query-cache.md)): the translation of a closure is cached by its location. A condition added from elsewhere must be part of the key, or be translated on its own.

`Database` also holds the state of the connection: the depth of `transaction()`, and whether MySQL cancelled the transaction after a deadlock.

## Options

### A. Conditions written once, applied by hand

A closure returned by a method is translated like any other: the fixtures already contain one (`Text::capitalized()`), and a captured value becomes a parameter ([ADR 0003](0003-closure-translation.md)).

```php
final class Posts
{
    public static function of(Tenant $tenant): \Closure
    {
        return static fn (Post $p) => $p->tenant === $tenant;
    }
}

$db->from(Post::class)->where(Posts::of($tenant))->where(fn (Post $p) => $p->published);
```

- **For:** available today, needs only documentation and a test with a captured value. Nothing hidden, nothing new to keep compatible.
- **Against:** a forgotten `where()` leaks data. It does not reach the rows loaded by `include()`, nor the subqueries of `array_any()`.

### B. Filters enabled on `Database`, as in Doctrine

```php
$db->enable(new TenantFilter($tenant));
```

- **For:** familiar to the users of Doctrine; a query cannot forget the condition.
- **Against:** state in a service shared by the requests of a worker, which leaks from one request to the next when it is not disabled; hidden conditions, against ADR 0001.

### C. A filtered `Database`, built for the request (proposed)

```php
final readonly class TenantFilter implements Filter
{
    public function __construct(private Tenant $tenant) {}

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Post::class => fn (Post $p) => $p->tenant === $this->tenant,
            Invoice::class => fn (Invoice $i) => $i->tenant === $this->tenant,
            default => null,
        };
    }
}

$db = $db->filtered(new TenantFilter($tenant));     // a new object: the one of the worker is unchanged
$db->from(Post::class)->toList();                   // WHERE "tenant_id" = ?
$db->unfiltered(TenantFilter::class)->from(Post::class)->count();
```

- **For:** a query cannot forget the condition. Nothing is stored in the shared `Database`, so nothing leaks between requests. `toSql()` and the query logger show the condition. Each condition is a closure of its own, translated and cached as any other.
- **Against:** the connection state must move to an object shared by `Database` and its filtered copies, so that a transaction opened on one is seen by the others. In Symfony and Laravel, the filtered `Database` must be built per request and injected, instead of the shared service.

### D. Row-level security of PostgreSQL

The database checks a [policy][pg-rls] on each row, from a setting of the connection, such as `SET app.tenant = '42'`.

- **For:** the strongest guarantee: it also covers raw SQL and the other clients of the database.
- **Against:** PostgreSQL only: MySQL, MariaDB and SQLite have no equivalent. The setting must be reset between requests in worker mode.

## Decision

Option C, with option A documented for the conditions that are not a matter of security, and option D documented for PostgreSQL.

1. **Where the condition applies:** every query of `from()`, its aggregates, `page()`, `groupBy()`, the set-based `update()` and `delete()`, and the collections loaded by `include()`, which are queries of their own.
2. **Joins and subqueries:** a query that reads a filtered entity through a relation to one entity (in a condition, a projection, a sort or `include()`), or through a subquery (`array_any()` on a collection), throws a `LogicException` that names the entity, rather than return rows that the filter should hide. The SQL of those is translated once and cached with the closure that contains them, while the conditions of filters change with each request. Throwing now lets a later version add the condition there without breaking anything: only the queries that throw today change.
3. **Where it does not apply:** `insert()`, `update()`, `delete()` and `upsert()` of entities, which write the given objects; `reference()`; `call()` and raw SQL. The guide says so next to the example.
4. **Cache:** the closure of a filter has its own key and is added to the conditions of the query, as a second `where()` would be. The SQL of a query without filters does not change.
5. **Several filters:** combined with `AND`. `unfiltered()` takes the class of the filters to remove, and returns another copy.
6. **Soft delete:** a filter hides the deleted rows. `delete()` still runs `DELETE`: turning it into an `UPDATE` would be a hidden write ([ADR 0010](0010-writes.md)). The application writes `deleted_at` itself.

### Not in this version

- The condition of a filter in a join or a subquery, instead of the exception: it needs a translation of the closure of the filter in the alias of the join or of the subquery. The native filters of [ADR 0028](0028-native-filters.md) do it for soft delete and tenants, whose condition is a column known from the mapping. Done in 1.1.0 by [ADR 0030](0030-filters-in-joins-and-subqueries.md).
- Filters declared with an attribute on the entity: a closure in an attribute needs [PHP 8.5][closures-const], and Eyrie supports 8.4 ([ADR 0002](0002-php-version-strategy.md)).
- Helping to write the policies of option D in migrations.

## Consequences

- A filtered `Database` is an object per request: cheap, since it shares the connection, the compiler and the cache.
- The connection state moves out of `Database`, into the internal `ConnectionState`: without effect on the public API.
- The Symfony and Laravel guides show how to build the filtered `Database` from the current user.

[doctrine-filters]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/filters.html
[pg-rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
[closures-const]: https://wiki.php.net/rfc/closures_in_const_expr
