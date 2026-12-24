# ADR 0029: Shared locks and NOWAIT

- **Status:** Accepted
- **Date:** 2026-12-24
- **Version:** 0.12.0

## Context

`forUpdate(bool $skipLocked = false)` adds `FOR UPDATE OF t0`, or `FOR UPDATE` on MariaDB, and does nothing on SQLite ([ADR 0019](0019-streaming-locks-and-subqueries.md), [ADR 0022](0022-sqlite.md), [ADR 0024](0024-mysql.md)). Two needs are not covered:

- **A shared lock:** read rows and keep them unchanged until the end of the transaction, while other transactions can still read and share-lock them. Example: check the stock of the products of an order before inserting its lines, without blocking the other orders that read the same products.
- **Fail instead of waiting:** a request that should answer at once, such as a user editing a record that another one holds, wants an error rather than a wait until the lock timeout.

After 1.0.0 the signature of `forUpdate()` is frozen ([ADR 0014](0014-public-api-and-compatibility.md)). The shape of both needs has to be chosen now, even if they were added later.

The clauses were tried on 24 December 2026, on PostgreSQL 18, MySQL 8.4 and MariaDB 11.8, on a `SELECT` with a `LEFT JOIN`:

| | PostgreSQL | MySQL | MariaDB |
|---|---|---|---|
| Documentation | [PostgreSQL][pg] | [MySQL][mysql] | [MariaDB][mariadb-share], [MariaDB][mariadb-wait] |
| Shared lock | `FOR SHARE OF t0` | `FOR SHARE OF t0` | `LOCK IN SHARE MODE`, no `OF`: `FOR SHARE` is a syntax error |
| `NOWAIT` | `FOR UPDATE OF t0 NOWAIT`, `FOR SHARE OF t0 NOWAIT` | the same | `FOR UPDATE NOWAIT`, `LOCK IN SHARE MODE NOWAIT` |
| `SKIP LOCKED` with a shared lock | yes | yes | yes |
| Without `OF` on a `LEFT JOIN` | refused: "cannot be applied to the nullable side of an outer join" | accepted | accepted |
| Error of `NOWAIT` on a locked row | SQLSTATE `55P03` | error 3572, SQLSTATE `HY000` | error 1205 "Lock wait timeout exceeded", SQLSTATE `HY000`: the same as a lock timeout |
| After this error | the transaction is aborted: every statement fails with `25P02` until the rollback | the transaction goes on | the transaction goes on |
| Wait at most n seconds | `SET LOCAL lock_timeout` | `SET SESSION innodb_lock_wait_timeout` | `WAIT n` in the clause |

PostgreSQL also has `FOR NO KEY UPDATE` and `FOR KEY SHARE`, which MySQL and MariaDB do not have. SQLite has no row locks: a single connection writes at a time.

## Options

### A. A second method, and named flags (chosen)

```php
$db->from(Product::class)->where(...)->forShare()->toList();
$db->from(Account::class)->where(...)->forUpdate(noWait: true)->first();
$db->from(Job::class)->where(...)->take(10)->forUpdate(skipLocked: true)->toList();
```

`forUpdate(bool $skipLocked = false, bool $noWait = false)` and `forShare(bool $skipLocked = false, bool $noWait = false)`.

| Pro | Con |
|---|---|
| No break: `forUpdate(skipLocked: true)` stays | `skipLocked: true, noWait: true` can be written, and throws at run time only |
| A timeout can be added later as a third named parameter, without a break | Two methods whose parameters repeat |
| The two lock modes that all databases share, and no more | |

### B. An enum for the wait

`forUpdate(Wait $wait = Wait::Block)`, with `Wait::Block`, `Wait::SkipLocked` and `Wait::NoWait`, and the same for `forShare()`.

| Pro | Con |
|---|---|
| A contradictory call cannot be written | Breaks `forUpdate(skipLocked: true)`, documented since 0.6.0 |
| One parameter instead of two | A timeout of n seconds cannot be an enum case: it would need another parameter or a class |

### C. One method with a mode

`lock(LockMode::Update, Wait::NoWait)`.

| Pro | Con |
|---|---|
| Room for `NoKeyUpdate` and `KeyShare` of PostgreSQL | Breaks `forUpdate()` |
| | Modes that exist on one database only, against the same meaning everywhere ([ADR 0024](0024-mysql.md)) |

### D. Keep `forUpdate()` as it is

| Pro | Con |
|---|---|
| Nothing to write | A shared lock or `NOWAIT` needs raw SQL through `execute()`, without hydration |
| | Adding them after 1.0.0 is possible only in the shape of option A, which is then imposed rather than chosen |

## Decision

Option A.

1. **`forShare()`:** `FOR SHARE OF t0` on PostgreSQL and MySQL, `LOCK IN SHARE MODE` on MariaDB, which also locks the rows of the joined tables, as `forUpdate()` does there. Nothing on SQLite, as `forUpdate()`.
2. **`noWait: true`:** adds `NOWAIT` on the three servers. With `skipLocked: true` as well, the call throws a `\LogicException`. On SQLite it throws, as `skipLocked: true` does.
3. **Error:** a row that cannot be locked at once throws `Eyrie\Exception\LockNotAvailableException`, which extends `\PDOException`, so that code that catches `\PDOException` still works. It is recognized by SQLSTATE `55P03` on PostgreSQL, error 3572 on MySQL, and on MariaDB by error 1205 when the query used `NOWAIT`: without `NOWAIT`, 1205 stays a lock timeout and is not converted.
4. **After the error:** PostgreSQL aborts the transaction, MySQL and MariaDB do not. Eyrie does not hide the difference. The guide shows the code that works on all of them: a nested `transaction()`, whose savepoint is rolled back on the exception, lets the outer transaction go on.
5. **Same rules as `forUpdate()`:** a transaction is required, `groupBy()` and `distinct()` refuse it, the rows of the relations loaded by a second query are not locked. The last call of `forUpdate()` or `forShare()` wins.

### Not in this version

- A timeout: `forUpdate(timeout: 2)`. It is a `SET LOCAL` on PostgreSQL, a session variable to restore on MySQL, and a clause on MariaDB. It can be added as a named parameter without a break.
- `FOR NO KEY UPDATE` and `FOR KEY SHARE` of PostgreSQL.
- Locking the rows of the joined tables on PostgreSQL and MySQL (`OF t0, t1`).

## Consequences

- `forUpdate()` keeps its signature and gains an optional parameter: no change for existing code.
- An application on MariaDB that catches error 1205 for its own lock timeouts is not affected, since only queries with `NOWAIT` are converted.
- Code that catches the exception and goes on in the same transaction works on MySQL and MariaDB, and fails on PostgreSQL. The guide and the docblock say to use a nested `transaction()`.

[pg]: https://www.postgresql.org/docs/current/sql-select.html#SQL-FOR-UPDATE-SHARE
[mysql]: https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html
[mariadb-share]: https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/selecting-data/lock-in-share-mode
[mariadb-wait]: https://mariadb.com/docs/server/reference/sql-statements/transactions/wait-and-nowait
