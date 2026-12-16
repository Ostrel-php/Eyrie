# ADR 0022: SQLite

- **Status:** Accepted
- **Date:** 2026-12-16
- **Version:** 0.10.0

## Context

Eyrie only speaks to PostgreSQL. A test of an application needs a server, and a command line tool or a small application cannot use Eyrie at all. SQLite needs no server: it is a part of PHP, in memory or in a file.

It is also the first other database, before MySQL. What it needs tells where the SQL of PostgreSQL must be set apart.

Each construct that Eyrie uses was tried on SQLite 3.54 and 3.40. Most of them work as they are: correlated subqueries, `IS DISTINCT FROM`, `RETURNING`, savepoints, `ON CONFLICT DO NOTHING`, aliases in `UPDATE` and `DELETE`. The other ones are listed below, and some give a wrong result instead of an error.

## Decision

### The same meaning as on PostgreSQL

A closure means what it means in PHP, whatever the database ([ADR 0006](0006-null-semantics.md)). The differences are corrected by Eyrie, not left to the application:

| | SQLite alone | Eyrie on SQLite |
|---|---|---|
| `str_contains()`, `str_starts_with()` | `LIKE` ignores the case: `'Ada' LIKE 'a%'` is true | `INSTR()`, and `str_ends_with()` of PHP |
| `mb_strtolower()`, `mb_strtoupper()` | `LOWER('É')` is `'É'` | the function of PHP |
| `$o->amount * 2 > 1.5` | false: a decimal parameter is a text, compared with a number | `CAST(? AS REAL)` |
| `in_array()`, `include()` | no arrays | `IN (SELECT value FROM json_each(?))`, through the index |
| `orderBy()` | null first | null last, as on PostgreSQL |
| `modify()`, `format()`, `diff()` | no type for a date | the methods of PHP |
| a selected condition | 1 or 0 | `true` or `false` |
| an `array` compared with `==` | two texts, with their keys in order | the keys are sorted when it is saved, as `JSONB` does |

**SQLite runs in the process of PHP,** so that a query can call PHP: what SQL lacks is the PHP function itself, with the same result by construction. `mb_strtolower()` on 200,000 rows took 18 ms, and `LOWER()` 12 ms. Such a condition does not use an index, except one on the same expression.

A closure accepted on one database is accepted on the other one: the patterns of `format()` and the durations of `modify()` are the ones of PostgreSQL, although PHP knows more of them.

For the same reason, a function with `#[SqlFunction]` runs its PHP body. A body that throws, because it was only meant for PostgreSQL, throws here too. SQL that calls another function of PHP is refused: an injection must not reach `system()`.

### The dialect

The renderer and the writes take what differs from a `Dialect`, internal, with one class for each database. The closures are translated by `SqlTranslator`, of which `SqliteTranslator` replaces the functions, and the tables are created and compared by `SqliteSchema`. The dialect comes from the driver of the PDO connection. When the connection is opened later, by a closure, the driver is given: `new Database(fn() => new \PDO(...), $cache, driver: 'sqlite')`. The Symfony bundle and the Laravel provider read it from their configuration: `DATABASE_URL="sqlite:///%kernel.project_dir%/var/app.db"`.

The key of a translated closure holds the dialect: an application can use both databases with one cache directory ([ADR 0004](0004-query-cache.md)).

SQLite 3.40 or later is required, the version of Debian 12. An older one is refused when the connection opens.

### Storage

1. **`STRICT` tables:** without it, SQLite saves the text `abc` in an `INTEGER` column.
2. **Types:** `int` and `bool` are `INTEGER`, `float` is `REAL`, and the other ones `TEXT`. The types of `#[Column]`, written for PostgreSQL, are converted: `VARCHAR(50)` and `uuid` are `TEXT`, `NUMERIC(10, 2)` is `REAL`.
3. **Dates** are texts in UTC with a fixed length, `2026-12-16 10:00:00.000000+00:00`: their order as texts is the one of time, which a text with its own offset does not have. A column declared as `DATE` or `TIMESTAMP` holds the local time, as on PostgreSQL: `2026-12-16`.
4. Foreign keys are enabled on each connection: SQLite ignores them by default.

### Writes

1. `insert()` of several entities runs one statement for each, in a transaction. SQLite documents that the rows of `RETURNING` come in an arbitrary order: the keys of a grouped insert could go to the wrong entities. 1,000 entities take 50 ms in memory and 60 ms in a file. Without the transaction, each statement waits for the disk: 100 rows took 2.7 seconds.
2. `forUpdate()` does nothing: SQLite has a single writer. With two connections, the transaction that had read a value changed since was refused (`database is locked`), so that no update is lost. `forUpdate(skipLocked: true)` throws.

### Creating the tables

```php
$db = new Database(new \PDO('sqlite::memory:'), $cache);
$db->createTables([__DIR__.'/../src/Entity']);
```

`createTables()` creates the tables of the entities, without migrations, on PostgreSQL too: a test no longer needs the files.

### Migrations

They are generated and checked as on PostgreSQL ([ADR 0015](0015-schema-management.md)), in files that hold the SQL of one database. SQLite only adds, renames and drops a column. For the rest, its documentation creates the table again: another name, the rows, then the name of the previous one.

1. **The foreign keys are disabled,** by the line `-- eyrie: foreign-keys-off`. With them, `DROP TABLE` deletes the rows that refer to the table, or fails. They can only be disabled outside of a transaction: the command does it, runs the file in a transaction, and cancels it when `PRAGMA foreign_key_check` finds a row that refers to nothing.
2. **What the entity does not know is kept:** columns, unique constraints, indexes, triggers, the actions of the foreign keys, and the last key given by `AUTOINCREMENT`. What Eyrie cannot write again, such as `CHECK`, leaves the statements in a comment, as everything that may lose data.
3. **The tables of another tool are accepted** when their types hold the same values, such as `VARCHAR(50)` for `TEXT`. A `DATETIME` is not: its values are converted to the format above, from the time zone of PHP.

### What is refused

`call()`, `from(function: ...)`, `#[Trigger]`, the `.sql` files of functions, the `using` option of an index, and `#[Generated]` without expression: SQLite has no stored code. The error names the feature and the database.

## Consequences

- The tables that Doctrine creates on SQLite become the ones of the converted entities ([ADR 0023](0023-rector-conversions.md)) with one generated migration, without losing a row: a test checks it.
- The integration tests run on both databases in CI, with the same closures and the same expected results, and on SQLite 3.40 without the `pdo_pgsql` extension.
- The shop of the benchmark gives the same 523 answers on both databases, with 20,000 rows.
- Eyrie on SQLite is a fast first level of tests. It does not replace a test on the database of production: locks, constraints checked later, plans and the functions of the application differ. The guide says so.
- `ext-pdo_pgsql` becomes a suggestion instead of a requirement, as `ext-pdo_sqlite`.
- A `NUMERIC` column is a floating point number on SQLite: an exact amount is better stored as an `int` of cents.
- On PostgreSQL, building a query takes 0.5 µs more, out of 10 µs for 5 closures: the values go through the dialect. The other measures of the benchmark do not change.
- The trials found a loss of precision on PostgreSQL too, fixed in this version: PDO writes a `float` with 14 digits.
- MySQL will need its own ADR, with the same trials: the dialect is not designed for it in advance.
