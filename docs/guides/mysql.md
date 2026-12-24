---
title: MySQL and MariaDB
description: "Run Eyrie on MySQL 8.4 or MariaDB 10.11, or later: connection, texts, dates, migrations, triggers and procedures."
---

Eyrie runs on MySQL 8.4 or later, and on MariaDB 10.11 or later, with the `pdo_mysql` extension. The entities and the closures are the same as on PostgreSQL, and mean the same:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** is required: Eyrie refuses a connection with another character set, with an `Eyrie\Exception\LogicException`.
- **`ATTR_FOUND_ROWS`** makes `update()` return the number of rows found, as on PostgreSQL, and not only of the ones whose values change.
- **`ATTR_MULTI_STATEMENTS => false`** is recommended: with several statements in one text, PDO would only report the errors of the first one.

These settings only matter without a framework. The [Symfony](symfony.md) bundle and the [Laravel](laravel.md) service provider open the connection with `charset=utf8mb4`, `ATTR_FOUND_ROWS` and `ATTR_MULTI_STATEMENTS => false` already: see [PDO options set by the integrations](configuration.md#pdo-options-set-by-the-integrations).

When a closure opens the connection, name the driver. Without it, the closure is read as a PostgreSQL connection, and the first statement throws `Eyrie\Exception\LogicException`:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

In a framework, all of this comes from the configuration: a `mysql://app:secret@localhost:3306/app` URL for [Symfony](symfony.md), a `mysql` connection for [Laravel](laravel.md). The query string of a URL is ignored: `?charset=` has no effect, as the integrations always use `utf8mb4`.

Eyrie changes the session of its connection: strict mode, UTC, and names between double quotes, as in standard SQL. Do not share this connection with code that writes texts between double quotes.

**For MariaDB,** name the driver `mariadb`: in the constructor, in a `mariadb://` URL, or with a `mariadb` connection of Laravel. A `mysql://` URL that has `serverVersion=11.8.10-MariaDB`, as for Doctrine, works too. Eyrie throws when the server is not the one that the driver names: `Eyrie\Exception\InvalidArgumentException` in the constructor for a `PDO` object, `Eyrie\Exception\LogicException` at the first statement for a closure.

## Texts

By default, MySQL ignores case and accents: `'ada' = 'ÀDA'`. The tables created by Eyrie compare texts exactly, as PHP does, with the collation `utf8mb4_0900_bin`, or `utf8mb4_nopad_bin` on MariaDB. It also applies to groups and unique constraints.

A `string` is a `LONGTEXT`. In a key, an index, a unique constraint or a foreign key, it is a `VARCHAR(255)`, because MySQL only indexes a text of limited size. `#[Column]` gives another size:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexed

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignores case and accents

    public string $notes;                                            // LONGTEXT
}
```

A longer text is refused, never cut. For `#[Index(expression: 'lower(email)')]`, give the column a `VARCHAR` type.

## What differs from PostgreSQL

- **Dates** are `DATETIME(6)` columns in UTC. Write them in this way if you insert rows without Eyrie.
- **Time zones:** `format()`, `modify()` and `setTimezone()` need the time zones of the server when the one of PHP is not UTC. Load them once, with `mariadb-tzinfo-to-sql` on MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **A number compared with a text:** MySQL alone finds that `'1abc'` equals `1`, and `'abc'` equals `0`. Eyrie compares the texts, and refuses a text that is not a number for a column of numbers.
- **Keys:** a key computed by a default value, such as `(UUID())`, cannot be read back. Give it in PHP.
- **`#[Generated]`:** the values are read back by one more query for each entity.
- **Foreign keys** are checked at once, and not at the end of the transaction. Insert two entities that refer to each other one without the other, then update.
- **`foreach` on a query:** the driver keeps the whole result in memory, about 5 MB for 100,000 rows of three columns.
- **A division by zero** gives `null` in a query, where PostgreSQL throws.
- **JSON:** `->>` needs another syntax in [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` and the options `where` and `using` of an index are refused.

## What differs on MariaDB

- **Computed values:** the keys and the values of `#[Generated]` are returned by `insert()` itself, also for a key such as `(UUID())`.
- **Indexes:** an index on an expression does not exist. Give the expression to a property, `#[Generated('lower(email)')]`, and index this property.
- **`forUpdate()` and `forShare()`** also lock the rows read through `include()` or a relation. `forShare()` is written `LOCK IN SHARE MODE`.
- **JSON** is kept as a text, with the order of its keys. Two values are still compared without this order.

## Changing the tables

The [migrations](migrations.md) are generated and checked as on PostgreSQL, with these differences:

- **A migration that fails is not cancelled:** MySQL commits after each `CREATE` and `ALTER`. `eyrie:migrations:status` shows it as `failed`. Fix the file from the statement that failed, then run `eyrie:migrations:run`: it continues from there.
- **On existing tables,** the types that hold the same values are kept, such as `INT` or `DATETIME`. The texts that ignore the case are converted: check the unique values first, and name the collation of the columns to keep as they are. Each `MODIFY COLUMN` copies the table: group them in one `ALTER TABLE` for a large one.
- **`createTables()`** cannot run in a transaction: it throws `Eyrie\Exception\LogicException`, as MySQL would commit the transaction when a table is created. See [Testing](testing.md).
- **A persistent connection** keeps the temporary tables and the variables of the previous request.

## Functions, procedures and triggers

They work as in [Functions and triggers](database.md), with the SQL of MySQL in the files. A function or a procedure is written as it is, without `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

A trigger of MySQL holds its own code: `function` names the file of its body.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- One trigger is created for each operation, named after the table: `order_lines_set_line_total_insert`.
- The options `when` and `each: 'statement'` and the operation `truncate` are refused: write the condition in the body, with `IF`.
- **Rights:** with its binary log, enabled by default, MySQL only lets an administrator create a function or a trigger. Run the migrations with such a user, or enable `log_bin_trust_function_creators`. Procedures need no such right.
