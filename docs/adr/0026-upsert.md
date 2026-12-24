# ADR 0026: Insert or update (upsert)

- **Status:** Accepted
- **Date:** 2026-12-24
- **Version:** 0.12.0

## Context

Imports and synchronizations write rows that may already exist: a product feed, users from an identity provider, daily counters. Today, they need either a read before each write, which costs a round trip and races with other writers, or raw SQL through `execute()`, which assigns no key to the entities and differs on each database.

Doctrine ORM has no upsert either: its documentation lists it among the [known limitations][doctrine]. Every supported database has one, with three syntaxes. They were tried on 24 December 2026, on PostgreSQL 18, SQLite 3.54, MySQL 8.4 and MariaDB 11.8:

| | PostgreSQL, SQLite | MariaDB | MySQL |
|---|---|---|---|
| Documentation | [PostgreSQL][pg], [SQLite][sqlite] | [MariaDB][mariadb] | [MySQL][mysql] |
| Syntax | `ON CONFLICT ("email") DO UPDATE SET "n" = EXCLUDED."n"` | `ON DUPLICATE KEY UPDATE "n" = VALUE("n")` | `AS new ON DUPLICATE KEY UPDATE "n" = new."n"` |
| Conflict target | named, must match a unique index | any unique key | any unique key |
| `RETURNING` | yes, updated rows included, in the order of the values | yes, updated rows included, in the order of the values | no |
| Same key twice in one statement | PostgreSQL refuses it, SQLite keeps the last row | the last row wins | the last row wins |
| Key of a row that was updated | returned | returned | unknown: `LAST_INSERT_ID()` only gives the first inserted key, and `ROW_COUNT()` counts 1 per insert and 2 per update |

On MySQL, `VALUES(column)` in the update clause still works but raises warning 1287: it is deprecated in favor of the row alias. MariaDB has no row alias. All four databases consume a generated key for a row that is updated, which leaves gaps.

## Options

### A. `Database::upsert()`, with the unique key as a closure (proposed)

```php
$db->upsert(fn (Product $p) => $p->sku, ...$products);
$db->upsert(fn (Price $p) => [$p->product, $p->currency], ...$prices);
```

- **For:** same shape as `insert()`; the key is checked by PHPStan and renamed by refactoring tools; every entity gets its primary key, as after `insert()`.
- **Against:** one more write method. On MySQL, it needs a second statement to read the keys.

### B. An option of `insert()`

`insert(object ...$entities)` is variadic: a named argument cannot follow the entities. It would need a new signature, which breaks every call.

### C. Set-based upsert from arrays, without entities

```php
$db->from(Product::class)->upsert(fn (Product $p) => $p->sku, $rows);
```

- **For:** the fastest for large imports: no objects are built.
- **Against:** the arrays are not typed, value objects and relations must be flattened by hand. It can be added later next to A, with the same SQL.

### D. Keep raw SQL

- **For:** nothing to maintain.
- **Against:** three syntaxes to write, no keys assigned, the conversion of values done by hand.

## Decision

Option A.

1. **Key:** the closure names the properties of the primary key or of a `#[Unique]` of the entity, else `upsert()` throws. A partial `#[Unique(where: ...)]` repeats its condition in `ON CONFLICT`, on PostgreSQL and SQLite.
2. **Updated columns:** every column that `insert()` would write, except the key and the primary key. An uninitialized property keeps its value in the existing row, when its column has a default or accepts `null`: PostgreSQL checks `NOT NULL` on the row it would insert before it looks for a conflict.
3. **Statements:** grouped and split as `insert()` does ([ADR 0010](0010-writes.md)), entities sorted by their relations ([ADR 0021](0021-properties-of-several-columns.md)). Two entities with the same key in one call throw before anything is sent, so that the four databases behave the same.
4. **Keys and generated values:** read from `RETURNING` on PostgreSQL, SQLite and MariaDB. On MySQL, a `SELECT` by the unique key follows. Since 0.12.1, every call runs in a transaction, even for one entity: reading the keys may throw after the write.
5. **MySQL and MariaDB:** they update on any unique key. When the table declares another unique key than the one given, apart from a primary key that the database generates, `upsert()` throws instead of updating a row that the closure did not name.
6. **`#[Version]`:** refused in this version. An update must check the version of the existing row, which `ON DUPLICATE KEY UPDATE` cannot do.
7. **Insert only when missing:** `insertMissing(fn (Product $p) => $p->sku, ...$products)` writes the missing rows and leaves the others unchanged (`ON CONFLICT DO NOTHING`, and on MySQL and MariaDB `ON DUPLICATE KEY UPDATE` of the key on itself, as `link()` does). `INSERT IGNORE` is not used: it also turns errors such as a truncated value into warnings. The entities that were not inserted get the primary key of the existing row.

### Not in this version

- An update computed from the existing row, such as adding to a counter: `fn (Stock $old, Stock $new) => ['quantity' => $old->quantity + $new->quantity]`. The translator would need a closure with two entities.
- Telling which entities were inserted and which were updated.
- Option C.

## Consequences

- An import is one statement per batch on PostgreSQL, SQLite and MariaDB, two on MySQL.
- The key must be a unique index of the database: Eyrie relies on the `#[Unique]` attributes, and a unique index added by hand in a migration is not known.
- Generated keys have gaps after updates, on the four databases.

[doctrine]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/limitations-and-known-issues.html
[pg]: https://www.postgresql.org/docs/current/sql-insert.html
[sqlite]: https://www.sqlite.org/lang_upsert.html
[mariadb]: https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/inserting-loading-data/insert-on-duplicate-key-update
[mysql]: https://dev.mysql.com/doc/refman/8.4/en/insert-on-duplicate.html
