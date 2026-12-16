# ADR 0024: MySQL and MariaDB

- **Status:** Accepted
- **Date:** 2026-12-16
- **Version:** 0.11.0

## Context

Many PHP applications run on MySQL. Eyrie has a `Dialect` since [ADR 0022](0022-sqlite.md), which was not designed for MySQL in advance: what follows comes from trials. MariaDB, first planned for another version, is [a section](#mariadb) of this one: most of what MySQL needs serves it too.

Each construct that Eyrie uses was tried on MySQL 8.4 and 9.7, its two long-term versions, through PDO. Both give the same results. Two thirds of them work as they are, with the session described below: correlated subqueries, `IS NOT TRUE`, names of derived columns, `FOR UPDATE ... SKIP LOCKED`, comparisons of rows, aliases in `UPDATE` and `DELETE`, savepoints. The other ones are listed below, and some give a wrong result instead of an error.

## Decision

### The same meaning as on PostgreSQL

| | MySQL alone | Eyrie on MySQL |
|---|---|---|
| `$u->name == 0`, `$u->id == '1abc'` | true: the text becomes a number, as far as it looks like one | a number is sent as a text for a column of texts; a text that is not a number is refused for a column of numbers |
| `$u->name === 'ada'` | true for `'Ada'` and `'ÀDA'`: the default collation ignores case and accents | texts are compared exactly ([below](#texts)) |
| `update(fn => ['a' => $x->b, 'b' => $x->a])` | `a` and `b` end with the same value: the assignments run from left to right | a column that the others read is assigned last; when two of them read each other, the new values come from a subquery |
| `null !== $a->x`, `$a->x !== $a->y` | no `IS DISTINCT FROM` | `NOT (x <=> y)` |
| `in_array()`, `include()` | no arrays | `IN (SELECT v FROM JSON_TABLE(?, ...))`, through the index: 11 ms for 10,000 keys, and 22 ms with a placeholder for each |
| `orderBy()` | null first, no `NULLS LAST` | `x IS NULL, x` |
| `$p->options == $array` | false: a JSON column is compared with a text | `CAST(? AS JSON)` |
| `trim()` | no list of characters | `REGEXP_REPLACE()` |
| `delete()` and `update()` with `take()`, or through a relation to the same table | refused | the keys are read in a derived table |
| a date | no type with a time zone | UTC, written and read as such |
| a selected condition | 1 or 0 | `true` or `false` |

A function with `#[SqlFunction]` is the one of the database, as on PostgreSQL.

### The session

Eyrie sets, on each connection: `ANSI_QUOTES` and `PIPES_AS_CONCAT`, so that the SQL stays the one of the standard, the strict mode, which refuses a value instead of cutting it, the time zone UTC, and the collation of the texts. **A connection given to Eyrie is changed too:** it should not be shared with code that writes `"text"` between double quotes.

The character set is checked and not set. PDO escapes the values with the one of its DSN: a session in `utf8mb4` on a connection in `gbk` would let a value end its text, and run the rest as SQL. Another character set than `utf8mb4` is refused, in the statement that prepares the session: no round trip is added.

The prepared statements of PDO stay emulated, its default: one round trip instead of two, 0.11 ms instead of 0.18, with the same types.

### Texts

A table created by Eyrie has the collation `utf8mb4_0900_bin`: `=`, `IN`, `LIKE`, `GROUP BY`, `DISTINCT` and unique constraints then mean what they mean in PHP, and use the indexes. The collation is the property of a column: adding `COLLATE` to each condition would leave the groups and the unique constraints wrong.

On an existing table, `eyrie:schema:check` reports the columns that ignore the case. `#[Column(type: 'VARCHAR(255) COLLATE utf8mb4_unicode_ci')]` keeps one on purpose.

### Types

1. `int` is `BIGINT`, `bool` is `BOOLEAN`, `float` is `DOUBLE`, `array` is `JSON`, and a key numbered by the database `AUTO_INCREMENT`.
2. `string` is `LONGTEXT`, without limit as on PostgreSQL. MySQL cannot index a text of any size: it is `VARCHAR(255)` in a key, an index, a unique constraint or a foreign key. `#[Column(type: 'VARCHAR(100)')]` gives another size, indexed or not. A longer value is refused, never cut.
3. Dates are `DATETIME(6)` in UTC. `TIMESTAMP` ends in 2038. `uuid` is `CHAR(36)`.

### Writes

1. `insert()` of several entities stays one statement. MySQL has no `RETURNING`: the keys are computed from `LAST_INSERT_ID()`, the first one of the statement. The manual guarantees that they follow each other when only such statements run, and no more when an `INSERT ... SELECT` runs at the same time. 600 groups of 300 rows, with three such writers on the same table, always had their keys in order, as a statement whose number of rows is known takes them at once. The official Java connector computes the keys in the same way.
2. A foreign key is checked at once: MySQL cannot wait for the end of the transaction. Entities that refer to each other are inserted one without the other, then updated.
3. A deadlock cancels the whole transaction, and MySQL then runs the next statements alone, outside of it. Eyrie refuses them until `transaction()` ends, even when the code catches the error, as PostgreSQL does.
4. The values of `#[Generated]` are read by a second statement. A key given by a default value, such as `UUID()`, cannot be known: it is refused, PHP gives it.
5. `foreach` on a query receives the whole result, kept by the driver: 5 MB for 100,000 rows of three columns. The entities are still created by batches. MySQL accepts no other statement while a result is being read.

### Migrations

They are generated and checked as on the other databases. **MySQL commits after each `CREATE` and `ALTER`:** a migration that fails is not cancelled. The statements are run one by one, and the number of the ones that succeeded is saved before each one: a process that is stopped loses nothing either. `eyrie:migrations:status` shows the migration as failed, and once its file is fixed, `eyrie:migrations:run` continues from the statement that failed.

For the same reason, `createTables()` cannot run in the transaction of a test.

### Triggers, functions and procedures

They are declared and followed as on PostgreSQL ([ADR 0017](0017-database-functions-and-triggers.md)), with the SQL of MySQL in the files.

1. **Functions and procedures:** one `CREATE FUNCTION` or `CREATE PROCEDURE` in each `.sql` file. MySQL cannot replace one, nor cancel its creation to compare it: the migration drops it, creates it, and writes a hash of the file in its comment, which tells later whether the file changed.
2. **Triggers:** a trigger of MySQL has a body, and cannot call a function that changes the row. `#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]` takes the body from `set_line_total.sql`, such as `SET NEW.total = NEW.unit_price * NEW.quantity`. A trigger has a single event: one is created for each, named after the table as its name is unique in the database. The options `when` and `each: 'statement'` do not exist: the condition goes into the body.
3. **`call()`** reads the parameters of the procedure once, and returns the `OUT` and `INOUT` ones by name. PDO does not bind them: they go through variables of the session.
4. **The rights:** with its binary log, which is enabled by default, MySQL only lets an administrator create a trigger or a function, unless `log_bin_trust_function_creators` is on. The error tells it. Procedures have no such limit.
5. The statements of a migration are separated as the `mysql` client does, with `DELIMITER` around a body.

### MariaDB

Its four versions with long-term support were tried: 10.11, 11.4, 11.8 and 12.3. It has the PDO driver of MySQL, and the SQL of a query is written before the connection is opened: **its driver is therefore named,** `mariadb`, in the constructor, in the URL, or in the configuration of Laravel. A URL of MySQL whose `serverVersion` tells MariaDB, as for Doctrine, is understood. Eyrie throws when the server is not the one that was named.

`Mariadb` extends the dialect of MySQL, and the translation of the closures is shared. What differs:

| | MySQL | MariaDB |
|---|---|---|
| The keys and the computed values of `insert()` | computed from the first key, then read | `INSERT ... RETURNING`: a key such as `UUID()` is known too |
| The exact collation | `utf8mb4_0900_bin` | `utf8mb4_nopad_bin` |
| JSON | its own type | a text: `JSON_NORMALIZE()` on both sides of a comparison. `JSON_EQUALS()` finds the rows without value |
| A row changed since the transaction read it | an `UPDATE` sees it as it is now | since 11.6.2, the whole transaction is cancelled. Eyrie sets `innodb_snapshot_isolation` to `OFF`: `#[Version]` throws its `StaleEntityException`, as on the other databases |
| `forUpdate()` | `FOR UPDATE OF t0` | no `OF`: the rows of the joined tables are locked too |
| An index on an expression | yes | no: it is refused, with the advice to index a property with `#[Generated]` |
| The names of the columns of a derived table | in its alias | in a `WITH` |

Its type `UUID` is not used: it refuses the identifiers that do not follow its standard, such as a ULID written as a UUID. The column is a `CHAR(36)`, as on MySQL, and an existing `UUID` column is accepted.

### What is refused

- MySQL before 8.4, MariaDB before 10.11, and a connection whose character set is not `utf8mb4`.
- `from(function: ...)`: a function of MySQL returns a single value.
- The options `where` and `using` of an index.
- A time zone by its name, such as `Europe/Paris`, when the tables of time zones of the server are empty: MySQL then returns `null`. Eyrie checks it once, and throws.

## Consequences

- The integration tests run on the four databases, with the same closures and the same expected results, on MySQL 8.4 and 9.7, and on MariaDB 10.11, 11.4, 11.8 and 12.3.
- The demo shop gave the same answers on PostgreSQL, MySQL and MariaDB to 481 calls, a quarter of which write, with the same 110,000 rows.
- The dialect also converts the values that are read: a date without offset is in UTC on MySQL. The cost on PostgreSQL was measured before and after: building a query, reading rows and inserting them take the same time.
- `ext-pdo_mysql` becomes a suggestion, as the two other ones.
- A text in an index is limited to 255 characters, unless `#[Column]` says otherwise.
- An application that uses two databases needs two directories of functions: their SQL is not the same.
- Moving from Doctrine, the columns keep their collation until a migration changes them: the conditions on them ignore the case, as they did.
