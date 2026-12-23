# ADR 0019: Streaming, locks and subqueries

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

A query read all its results at once, could not lock rows, and could only reach other tables through relations. The question is how to write each of these without leaving PHP: a closure keeps its meaning in memory ([ADR 0001](0001-positioning.md), principle 3).

## Decision

### Reading by batches

`foreach ($query as $user)` reads the results by batches of 1,000 rows, from a cursor of PostgreSQL. PDO otherwise receives the whole result before the first row: 500,000 rows took 175 MB, and 1 MB with a cursor. The collections of `include()` are loaded for each batch, which another mode of PDO (one row at a time) would not allow on the same connection.

Outside of a transaction the cursor is declared `WITH HOLD`: the server computes the result first, and keeps no transaction open during the loop.

### Locks

`forUpdate()` adds `FOR UPDATE OF t0`: only the rows of the entity, as PostgreSQL refuses to lock the optional side of a join. `forUpdate(skipLocked: true)` serves a queue of jobs. Without a transaction it throws, as the lock would end at once.

### Filtered collections

`include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))` loads a part of a collection. The condition belongs to the query of the collection: it cannot use the owner.

### Queries on another entity

| PHP | SQL |
|---|---|
| `$db->from(Log::class)->any(fn(Log $l) => $l->email === $u->email)` | `EXISTS (SELECT 1 FROM logs s1 WHERE ...)` |
| `$db->from(Log::class)->where(fn(Log $l) => ...)->count()`, `sum()`, `average()`, `min()`, `max()` | `(SELECT COUNT(*) FROM logs s1 WHERE ...)` |
| `in_array($u->id, $query->toList())` | `u.id IN (SELECT ...)` |

The closures stay valid: in memory, they run one query for each element. No operator such as `ALL` is needed: `$p->price >= $db->from(...)->max(...)` says it.

The list of another query becomes a subquery when both read the same database. From another connection, the list is read and sent, as before. A query that depends on the entity must read the same database: this is checked when it runs.

### Pagination by cursor

`Query::page()` starts after the last row of the previous page: the cost does not depend on the number of the page. It came first in the `QueryPaginator` of Ostrel, which now calls it: a feature of the queries belongs to every application. The cursor holds the values of the sort, with the primary key last, and a hash of the order. When the directions are the same and no column is nullable, the condition is `(a, b) > (?, ?)`, which an index serves. Otherwise it is written key by key, with the place of the null values in the order.

## Consequences

- A loop on a query keeps its cursor until its end. Stopped early, it closes it when the variable of the query is released.
- `WITH HOLD` needs a connection that is not shared by several transactions, as PgBouncer does in transaction mode: run the loop in a transaction there.
- `distinct()` follows the rule of PostgreSQL: the sort must be one of the selected values.
