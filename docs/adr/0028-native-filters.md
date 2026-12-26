# ADR 0028: Native filters for soft delete and tenants

- **Status:** Accepted
- **Date:** 2026-12-24
- **Version:** 0.12.0

## Context

The filters of [ADR 0027](0027-query-filters.md) are closures: Eyrie cannot know what they mean. Their condition is added to the entity queried and to the collections loaded by `include()`. A query that reaches a filtered entity through a join or a subquery throws, because the SQL of those is translated once and cached with the closure that contains them.

The two most common uses of filters suffer from it:

- **Tenants:** when every entity has a tenant filter, as it should, almost every query that follows a relation throws.
- **Soft delete:** "the users who have an order under 50" must not count the deleted orders. A filter can hide the deleted orders from the list of orders, not from that subquery.

Both conditions are a comparison of one column: `"deleted_at" IS NULL`, `"tenant_id" = ?`. Eyrie knows the column from the mapping when it translates a closure. It can write the condition in any alias, and leave only the value of the tenant to the run time, as it already does for captured values ([ADR 0003](0003-closure-translation.md)).

Other tools: Doctrine has [SoftDeleteable][gedmo] in its extensions, a SQL filter with a listener that turns a removal into an update; Laravel has [soft deleting][laravel] in Eloquent, a global scope with `withTrashed()` and `restore()`. Neither handles tenants.

## Options

### A. Filters given by Eyrie, used with `filtered()`

`$db->filtered(new SoftDeleted(), new TenantOf($tenant))`, implementations of the `Filter` of ADR 0027.

- **For:** nothing new to learn.
- **Against:** they can be forgotten, like any filter. They are still closures for the translator, so the joins and subqueries keep throwing. They cannot protect the writes.

### B. Attributes in the mapping, applied by Eyrie everywhere (proposed)

```php
#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;          // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
}
```

- **For:** cannot be forgotten: the mapping says it. Complete from the start, in joins and subqueries. Eyrie also protects the writes, which a closure cannot express.
- **Against:** Eyrie decides how a soft delete and a tenant are stored. More public API to freeze before 1.0. The translator gets conditions that do not come from the closure.

### C. The generic filters only, translated everywhere later

- **For:** one concept.
- **Against:** the most expensive work of the three, and still no protection of the writes.

## Decision

Option B.

### Soft delete

1. `#[SoftDelete]` on one nullable `DateTimeImmutable` property of an entity. A row is deleted when the column is not null.
2. **Reads:** the deleted rows are left out of every query of the entity, of the collections loaded by `include()`, and of the subqueries of `array_any()`, `array_all()` and `count()` on a collection. It needs no request state: it applies to every `Database`, filtered or not.
3. **References are kept:** an entity reached by a many-to-one relation is read even when it is deleted, in a condition, a projection or `include()`. A deleted row still exists, and the row that refers to it still does: hiding it would make a non-nullable relation `null`, or hide the row that refers to it.
4. **Deleted rows on demand:** `$query->withDeleted()` reads them too, `$query->onlyDeleted()` reads only them.
5. **Writes:** `delete()` still runs `DELETE` ([ADR 0010](0010-writes.md)). `$db->softDelete(...$entities)` and `$db->restore(...$entities)` write the column by primary key and give it to the entities; `$query->softDelete()` writes it for every matching row.

### Tenant

6. `#[Tenant]` on one property: a column, or a many-to-one relation. All the entities with one share the same tenant type.
7. **The tenant of the request:** `$db->forTenant($tenant)` returns a copy, like `filtered()`. `$db->allTenants()` returns a copy without it, for administration and commands.
8. **Fail-safe:** a query, or a write, on an entity with a `#[Tenant]` throws when the database has neither `forTenant()` nor `allTenants()`. A forgotten tenant is an error, never all the rows.
9. **Reads:** the condition is added to every query of the entity, its collections and subqueries, and to the joins of a relation to one entity, in their `ON` clause: when the data is consistent, the related row has the same tenant and nothing changes. This covers the joins of paths given at run time, such as `orderByPath()`, since 0.12.1.
10. **Writes:** `insert()` gives the tenant to an entity whose property is not initialized, and refuses another one. `update()`, `delete()`, `softDelete()` and the set-based writes add the condition: a row of another tenant is not changed, and the write throws as for a stale entity. Since 0.12.1, `link()` and `unlink()` refuse an entity or a target of another tenant, read from the database when the entity is a reference.
11. **`upsert()`:** its key must contain the tenant property, so that a row of another tenant is never updated. Since 0.12.1, `upsert()` and `insertMissing()` refuse an entity with a `#[SoftDelete]`: a deleted row would match the key, and the entity would get a row that no query returns. Since 1.1.0, `upsert()` restores the row ([ADR 0034](0034-upsert-and-soft-delete.md)).

### Both

12. The generic filters of ADR 0027 are unchanged. A join or a subquery on an entity with a native filter no longer throws; it still throws for a generic filter.
13. Raw SQL, `call()` and `reference()` are not filtered. The guide shows the row-level security of PostgreSQL for a guarantee in the database itself.
14. **Migrations:** one index on the tenant column, then the column of the date of deletion, which every query of the entity reads: `(tenant_id, deleted_at)`, or one of them when the entity has a single attribute. It also serves a foreign key to the tenant, and is not created when an index already starts with these columns. An index on the date of deletion alone helps `onlyDeleted()` more than the other queries: when most rows are not deleted, the database may read the whole table for `IS NULL`. A `#[Unique]` of an entity with a `#[Tenant]` is expected to contain it, and `eyrie:schema:check` reports one that does not.

### Not in this version

- The tenant in the `ON` clause of a join made inside a subquery, such as `array_any($a->comments, fn(Comment $c) => $c->author->name === ...)`: the subquery has the condition of its own entity, and the related row has the same tenant when the data is consistent. Done in 1.1.0 by [ADR 0030](0030-filters-in-joins-and-subqueries.md).
- A soft delete stored as a boolean, or a status.
- Several tenant properties on one entity, or tenants of different types.
- Purging the rows deleted for a given time.

## Consequences

- The translator receives the native filters of the entities it reads, and writes their conditions in the alias of each join and subquery. Whether a tenant is set, and its value, are known at run time only: they are rendered as captured values are.
- Soft delete and tenants become part of the mapping: an entity says how its rows are hidden, which the migrations and the code tools can read.
- The writes check the tenant, which a filter of ADR 0027 cannot do.

[gedmo]: https://github.com/doctrine-extensions/DoctrineExtensions/blob/main/doc/soft-deleteable.md
[laravel]: https://laravel.com/docs/13.x/eloquent#soft-deleting
