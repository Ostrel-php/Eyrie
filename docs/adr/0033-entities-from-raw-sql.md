# ADR 0033: Entities from raw SQL

- **Status:** Accepted
- **Date:** 2026-12-26
- **Version:** 1.1.0

## Context

Some queries have no closure: a recursive [common table expression][cte] for a tree, a `UNION`, a window function, a full-text search. `fetchAll()` and `iterate()` run them, and return rows: the application builds its entities by hand, and applies the tenant and the filters itself, or forgets them.

Doctrine has `NativeQuery`, whose result is mapped by a `ResultSetMapping`. Entity Framework has [`FromSql()`][fromsql]: the SQL becomes the source of a query, to which LINQ operators are added.

## Options

### A. A method that returns a list of entities

`$db->fetchEntities(Category::class, $sql, $params)`.

- **For:** the smallest addition.
- **Against:** the tenant, the soft delete and the filters are not applied, without a word. No `include()`, no `count()`, no page: each needs its own SQL.

### B. The SQL as the source of a query (chosen)

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn (Category $c) => $c->isPublished)->include(fn (Category $c) => $c->products)->toList();
```

- **For:** every operator works, and the conditions of the tenant, of the soft delete and of the filters are added around the SQL. `from(function: ...)` already reads another source than the table.
- **Against:** the SQL runs in a subquery, which has no order of its own.

## Decision

Option B, on the four databases.

1. **The statement** is a `SELECT` that returns the columns of the table of the entity, by their names. Others are ignored. A missing one is an error of the database.
2. **The parameters** are positional, and converted as for `fetchAll()`.
3. **The conditions around it:** the tenant, the soft delete and the filters apply to the rows that the SQL returns, not to the tables that it reads: a count or a sum computed by the SQL sees every tenant.
4. **The order** of the SQL is not kept: `orderBy()` gives one. MariaDB drops the `ORDER BY` of a subquery without `LIMIT`.
5. **Set-based `update()` and `delete()`** change the rows of the table whose primary key the SQL returns.
6. **`forUpdate()` and `forShare()`** throw a `LogicException`: the databases do not agree on what is locked in a subquery. Lock in the SQL, or by the primary keys that it returns.

### Not in this version

- A result that is not an entity: `fetchAll()`, or an entity mapped to a view, in `ignored_tables`.
- `fromSql()` inside a closure.

## Consequences

- Common table expressions, `UNION` and window functions are available to entities, without a syntax of Eyrie for each.
- The SQL is not checked by the warm-up nor by PHPStan: it is a string.

[cte]: https://www.postgresql.org/docs/current/queries-with.html
[fromsql]: https://learn.microsoft.com/en-us/ef/core/querying/sql-queries
