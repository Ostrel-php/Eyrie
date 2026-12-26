---
title: Soft delete and tenants
description: Hide deleted rows and keep each tenant to its own rows, in every query and every write.
---

Two mapping attributes hide rows from every query of an entity and check its writes:

- `#[SoftDelete]` marks a row as deleted with a date, instead of removing it.
- `#[Tenant]` keeps a query or a write to the rows of one tenant, such as the customer of a SaaS application.

Eyrie applies them itself, also in the joins and subqueries that reach the entity. They cannot be forgotten in one query, as a condition copied into each `where()` could be. The [filters](queries.md#filters-for-every-query) cover the other conditions that every query must have.

The examples of this page use these two entities:

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'customers')]
final class Customer
{
    public int $id;
    public string $name;
}

#[Entity(table: 'invoices')]
final class Invoice
{
    public int $id;
    public int $total;

    #[Tenant]
    public Customer $tenant;                         // column tenant_id

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;    // column deleted_at
}
```

An entity can have one of the two attributes, both, or none. Both are described in the [mapping reference](../api/mapping.md#softdelete).

## Soft delete

`#[SoftDelete]` goes on one nullable `DateTimeImmutable` property. A row is deleted when its column is not `NULL`.

### Reading

The deleted rows are left out of:

- every query of the entity: `toList()`, `first()`, `count()`, the aggregates, `page()`, `groupBy()`;
- the collections loaded by `include()`, such as `$c->invoices`;
- the subqueries of `array_any()`, `array_all()` and `count()` on a collection, and the queries of another entity written in a closure (see [Other entities](queries.md#other-entities)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

An entity reached by a many-to-one relation is still read when it is deleted, in a condition, a projection or `include()`. A deleted row still exists, and so does the row that refers to it: hiding it would make a non-nullable relation `null`. If `Customer` had a `#[SoftDelete]`, an invoice of a deleted customer would keep its customer.

Two methods read the deleted rows on demand:

```php
$db->from(Invoice::class)->withDeleted()->toList();   // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();   // only the deleted rows
```

They apply to the entity queried. The collections loaded by `include()` and the subqueries still leave their deleted rows out. On an entity without `#[SoftDelete]`, `withDeleted()` and `onlyDeleted()` throw an `Eyrie\Exception\LogicException`.

### Writing

| Call | What it does |
|---|---|
| `$db->softDelete(...$invoices)` | Writes the current date in the column, by primary key, and gives it to each entity |
| `$db->restore(...$invoices)` | Writes `NULL` in the column, and gives it to each entity |
| `$query->softDelete()` | Writes the current date for every matching row, in one statement. Returns the number of rows |
| `$db->delete(...$invoices)`, `$query->delete()` | Run a `DELETE`: the rows are removed, as on any entity |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Several entities given to `softDelete()` or `restore()` are written in one transaction. These methods throw an `Eyrie\Exception\LogicException` for an entity without `#[SoftDelete]`, and a `Eyrie\Exception\StaleEntityException` when an entity with a `#[Version]` was changed since it was loaded.

The set-based `delete()`, `update()` and `softDelete()` of a query leave out the rows already deleted, like any query. To purge them, add `withDeleted()`:

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **restores** the deleted row that has the key, as the entity given is not deleted: an import brings back what a user had deleted. An entity whose date of deletion is set writes it. With a key that leaves the deleted rows out, `#[Unique('sku', where: 'deleted_at IS NULL')]` on PostgreSQL and SQLite, a new row is inserted next to the deleted one, and a deleted entity throws an `Eyrie\Exception\LogicException`: it would be inserted again by each call.

`insertMissing()` changes no existing row: it refuses an entity with a `#[SoftDelete]`, with an `Eyrie\Exception\LogicException`, unless its key leaves the deleted rows out.

## Tenants

`#[Tenant]` goes on one property: a many-to-one relation, such as `public Customer $tenant`, or a column, such as `public int $tenantId`. All the entities with a `#[Tenant]` share the same type of tenant.

### Choosing the tenant

`forTenant()` returns a copy of the database that only sees the rows of one tenant. `allTenants()` returns a copy that sees the rows of every tenant, for administration pages and commands:

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

The tenant given to `forTenant()` can be:

- an entity, such as the customer of the request;
- the value of the tenant column: an `int`, a `string`, a `BackedEnum`, or a [value object](types.md#value-objects) stored as an integer or a text, such as a `Uuid`.

Another object throws an `Eyrie\Exception\InvalidArgumentException`.

The copy shares the connection and the transaction of the database it comes from, which is unchanged. Create it for each request, from the current user: a tenant kept in a shared service would pass to the next request in worker mode. The [Symfony](symfony.md#filtering-by-the-current-user) and [Laravel](laravel.md#filtering-by-the-current-user) guides show where.

### Fail-safe

A query or a write on an entity with a `#[Tenant]` throws an `Eyrie\Exception\LogicException` when the database has neither `forTenant()` nor `allTenants()`:

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

A forgotten tenant is an error, never the rows of every tenant.

### Reading

The condition on the tenant is added to:

- every query of the entity, including its aggregates, pages and groups;
- the collections loaded by `include()`, and the subqueries of `array_any()`, `array_all()` and `count()`;
- the queries of another entity written in a closure;
- the `ON` clause of the joins of a relation to one entity, also when the path comes from `orderByPath()` or `wherePath()`.

When the data is consistent, a related row has the same tenant, and the join condition changes nothing. Since 1.1, a join made inside a subquery, such as `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`, has it too: a query that reads an entity with a `#[Tenant]` there needs `forTenant()` or `allTenants()`, as any other.

When the data is not consistent, a relation to a row of another tenant is read as `null`. `include()` of a relation that cannot be null then throws an `Eyrie\Exception\LogicException` that names it: correct the foreign key, or read the row with `allTenants()`.

### Writing

| Call | Rule |
|---|---|
| `insert()` | Gives the tenant to an entity whose tenant property is not initialized. An entity of another tenant throws an `Eyrie\Exception\LogicException` |
| `update()`, `delete()`, `softDelete()` of entities | Only change a row of the tenant. The row of another tenant is left unchanged, and the call throws an `Eyrie\Exception\StaleEntityException`, as for a stale entity |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Add the condition: only the rows of the tenant change |
| `link()`, `unlink()` | Refuse an entity or a target of another tenant with an `Eyrie\Exception\LogicException`. A reference is checked by reading its row |
| `upsert()`, `insertMissing()` | The key must contain the tenant property, so that the row of another tenant is never updated. Otherwise they throw an `Eyrie\Exception\LogicException` |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant is now $customer
```

With `allTenants()`, the writes are not checked: the entities give their own tenant.

A nullable relation to a row of another tenant is read as `null` by `include()`, and `update()` keeps its foreign key. Use `track()` to update a `clone` of the entity, or one taken back from a session: see [Updating a copy of an entity with a hidden relation](queries.md#updating-a-copy-of-an-entity-with-a-hidden-relation).

### Schema

A generated migration (`eyrie:migrations:generate`) creates one index on the tenant column, then the column of the date of deletion, which every query of the entity reads: `(tenant_id, deleted_at)`, or one of them when the entity has a single attribute. It also serves a foreign key to the tenant, and it is not created when an index already starts with these columns. See [Migrations](migrations.md).

A `#[Unique]` of an entity with a `#[Tenant]` should contain the tenant column: otherwise two tenants could not have the same value. `eyrie:schema:check` warns about one that does not.

## What is not filtered

Raw SQL (`fetchAll()`, `iterate()`, `execute()`), `call()` and `reference()` are not filtered: Eyrie does not change the SQL written by hand, and `reference()` reads no row. The rows of [`fromSql()`](queries.md#entities-from-raw-sql) are filtered, not the tables that its SQL reads.

On PostgreSQL, [row-level security][rls] checks a condition in the database itself, for raw SQL and the other clients too. For example, with the tenant stored in a setting of the transaction:

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invoices
    USING (tenant_id = current_setting('app.tenant_id')::int);
```

```php
$db->transaction(function (Database $db) use ($customer) {
    $db->fetchAll("SELECT set_config('app.tenant_id', ?, true)", [(string) $customer->id]);
    // the queries of this transaction only see the rows of this customer
});
```

The owner of a table and the superusers are not subject to its policies, unless the table has `FORCE ROW LEVEL SECURITY`: connect the application with another role.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
