# ADR 0030: Filters in joins and subqueries

- **Status:** Accepted
- **Date:** 2026-12-25
- **Version:** 1.1.0

## Context

The filters of [ADR 0027](0027-query-filters.md) add their condition to the entity queried and to the collections loaded by `include()`. A query that reads a filtered entity through a relation to one entity (a condition, a projection, a sort, a path or `include()`), or through a subquery (`array_any()`, `array_all()` or `count()` on a collection, a query on another entity), throws a `LogicException`. ADR 0027 chose to throw so that a later version could add the condition without a break: only the queries that throw change.

The native filters of [ADR 0028](0028-native-filters.md) already reach joins and subqueries, because their condition is one column known from the mapping. The condition of a generic filter is a closure, and it changes with each request, while the SQL of the closure that contains the join or the subquery is translated once and cached.

The limit is met as soon as an application filters two related entities, such as the invoices and the customers of a region: "the invoices of the customers named Smith" throws.

Doctrine adds the SQL of its [filters][doctrine-filters] to the `ON` clause of the joins of the entity, and to its own queries: with a `LEFT JOIN`, a hidden entity reads as null; with an inner `JOIN`, the row that refers to it is left out.

## Options

### A. Keep throwing

- **For:** nothing to change.
- **Against:** the filters stay unusable on related entities, which is where an application needs them.

### B. The condition at run time, in the alias of each join and subquery (chosen)

The translation of a closure keeps a placeholder after each join and in each subquery, with the alias and the entity. When the query runs, the placeholder is replaced with the conditions of the filters of that entity, translated in that alias.

- **For:** the SQL of a database without filters does not change, and the cache stays keyed by the location of the closure. The condition of a filter is still a closure, translated and cached on its own, once for each alias.
- **Against:** a condition that reads other tables (a relation, a subquery) cannot be written in the `ON` clause of a join, which only sees the tables before it. It needs another form.

### C. Translate the closures again for each set of filters

- **For:** the simplest translation: the conditions are part of the tree.
- **Against:** the cache would be keyed by the filters of the request, whose values change: one translation for each tenant or region. Against [ADR 0004](0004-query-cache.md).

## Decision

Option B.

1. **Subqueries:** the condition is added to the `WHERE` clause of the subqueries of `array_any()`, `array_all()` and `count()` on a collection, and of the queries on another entity in a closure. A hidden row is neither matched nor counted, as in the collections loaded by `include()`.
2. **Joins of a nullable relation:** the condition is added to the `ON` clause of the `LEFT JOIN`, as Doctrine does and as the tenant of ADR 0028 is. A hidden entity reads as a missing one: the values read through the relation are `null`, which the translation already handles ([ADR 0006](0006-null-semantics.md)), and so is the property given by `include()`. The writes know that this `null` is not a value of the application: `update()` and `upsert()` leave the foreign key, as they do for a relation that is not loaded. The object returned by the query carries this knowledge: a `clone` or an unserialized copy does not, and writes the `null`. `track()` on the copy writes only what changed, which the guide shows. Leaving the property uninitialized would survive a copy, but reading it would throw on the rows with a hidden entity only: a page would fail according to its data. The `null` was preferred, with this limit.
3. **Joins of a relation that cannot be null:** the row that reads through the relation is left out, as an inner join would do, which such a relation is. The condition goes to the `WHERE` clause: `(<primary key of the join> IS NULL OR <condition>)`, the primary key being null only when the row it is joined from is itself missing. Reading `null` there would break the type of the relation and the null semantics of the translation: a projection into an object would throw a `TypeError`, a negation would be unknown instead of true, and the databases sort the nulls in different places. This applies to a condition, a projection, a sort, a path and `include()`, and to every method of the query: `count()` and `any()` read the relations of the projection, of the order or of `include()` when a filter applies, to agree with `toList()`. For any relation, the foreign key itself, such as `$o->customer->id` or `$o->customer === null`, is a column of the row queried: it needs no join, and hides nothing.
4. **The form of the condition:** a condition that reads only the columns of its entity, the captured values and the foreign keys compared with an entity (`$i->region === $this->region`) is written in the alias, with no other table. A condition that reads a relation, a subquery or the list of another query is written as `EXISTS (SELECT 1 FROM <table> <alias> ... WHERE <primary key> = <primary key> AND <condition>)`, which the joins and subqueries of the condition can use. Its alias is short, a hash of the one of the join: PostgreSQL cuts the names after 63 bytes. On MySQL, it has the hint `NO_SEMIJOIN()`: with some plans, MySQL 8.4 turned it into a semijoin that lost its conditions, and read the hidden rows.
5. **Joins inside subqueries,** such as `array_any($a->comments, fn(Comment $c) => $c->author->name === $name)`, get the conditions of their entity too, the tenant of ADR 0028 included, which this ADR moves out of its "Not in this version".
6. **Filters are not applied to filters:** the joins and subqueries of the condition of a filter get the native filters of their entity, not the generic ones. A filter of `User` that reads `Country`, and a filter of `Country` that reads `User`, would otherwise call each other without end. The condition of the entity queried joins the query as any `where()`, unless the query reads one of its joins with filters: it then has an `EXISTS` of its own, as a hidden entity read as `null` would satisfy a `!==`.
7. **A query inside a closure** is a part of the SQL of the one around it, with its filters and its tenant. When the copy of the database that it starts from has a filter or a tenant that the outer one does not have, the query throws, instead of ignoring them as it did in 1.0.
8. **Cache:** the condition of a filter is translated once for each alias where it is added, and cached with its location, its purpose and the alias. Their number is bounded by the code.

### Not in this version

- The soft delete of ADR 0028 stays out of the joins: a deleted entity is still read through a many-to-one relation (ADR 0028, point 3).
- A filter whose condition must be checked on the rows written, as `#[Tenant]` does: the writes of entities stay unfiltered (ADR 0027, point 3).

## Consequences

- The queries that threw now run; nothing else changes for a database without filters, except the tenant now added to the joins inside subqueries. It does not change the results of consistent data, but a query that reads an entity with a `#[Tenant]` there now throws without `forTenant()` nor `allTenants()`: it read the rows of every tenant.
- The `LogicException` of ADR 0027 disappears.
- A query that reads through a relation that cannot be null returns fewer rows when the entity of the relation is hidden: the rows of a query depend on the relations it reads, as with an inner join in SQL. A filter given to both entities, such as a region or a tenant, keeps the data consistent and avoids it.
- The renderer receives the conditions of the filters from the database, as it receives the tenant.

[doctrine-filters]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/filters.html
