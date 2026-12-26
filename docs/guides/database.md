---
title: Functions and triggers
description: Keep functions, procedures and triggers of PostgreSQL with the code, use them from the entities and the queries, and run raw SQL.
---

Some rules are better kept by the database, such as a total that must stay right whatever writes the row. Eyrie keeps their SQL in your project, follows their changes in the migrations, and lets entities and closures use them.

This page shows the SQL of PostgreSQL. [On MySQL](mysql.md#functions-procedures-and-triggers), the files are written in another way; SQLite has no stored code.

## Functions and procedures

Write each one in an `.sql` file of the directory of the functions, with `CREATE OR REPLACE`. This directory is set by the `functions` option:

| Setup | Option | Default |
|---|---|---|
| Symfony | `eyrie.functions` in `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` in `config/eyrie.php` | `database_path('functions')` |
| [Without a framework](migrations.md#without-a-framework) | the `functions:` argument of `new Migrations()` | none: no function is followed |

See [Configuration](configuration.md) for every option.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` runs these files in a transaction that it cancels, and asks PostgreSQL what changed: a new function, or another body, goes to the next migration. `eyrie:schema:check` does the same in CI. A file can use a function of another one, whatever their names. Do not run these commands on a production database under load: they lock the tables of the triggers for a moment.

When the file of a function disappears, the next migration proposes to drop it, as a comment. The `ignored_functions` option (`ignoredFunctions:` of `new Migrations()`) lists the functions and triggers to keep, by name or pattern, such as `pgcrypto_*`: their removal is never proposed.

## Triggers

A trigger is declared on its entity, and its function written in a file:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Option | Meaning |
|---|---|
| `before`, `after` | The operations: `insert`, `update`, `delete`, `truncate` |
| `function` | The function to run |
| `name` | The name of the trigger, by default the one of the function |
| `when` | An SQL condition, such as `'NEW.price <> OLD.price'` |
| `each` | `row`, by default, or `statement` |

Triggers need PostgreSQL 14 or later. A new version of a function does not compute the existing rows again: add an `UPDATE` to the migration when it matters.

## Values computed by the database

A property with `#[Generated]` is never written. It is read back after each `insert()`, `update()` and `save()`, without another query.

For a computation on the same row, no trigger is needed: `#[Generated('unit_price * quantity')]` creates a column computed by PostgreSQL. Only the work of a `before` trigger is read back: load the entity again after an `after` trigger that changes it.

## Functions in closures

A static method or a function with `#[SqlFunction]` stands for a function of the database. Its signature gives the types:

```php
use Eyrie\Mapping\SqlFunction;

final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

A query never calls the PHP body (except on [SQLite](sqlite.md#what-differs-from-postgresql), which runs it): it can throw, or do the same computation, for the closures that you also use on loaded entities.

The attribute takes either `name`, the function of the database called with the arguments in order, or `expression`, any SQL with `{0}`, `{1}`... for the arguments by position, which covers the operators. Giving both, or neither, throws an `Eyrie\Exception\InvalidArgumentException` when the attribute is read.

## Procedures

`call()` runs a procedure, and returns its `OUT` and `INOUT` parameters by name:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- The arguments are the `IN` and `INOUT` parameters, by position or by name. They are sent as parameters, converted as in the queries (dates, enums, value objects).
- The result is an array of the `OUT` and `INOUT` parameters, by name, as the database returns them. A procedure without such parameters returns `[]`.
- The name, possibly with its schema (`accounting.close_month`), cannot be a parameter: it is checked, and a name that is not a valid identifier throws an `Eyrie\Exception\InvalidArgumentException`.
- On SQLite, which has no stored code, `call()` throws an `Eyrie\Exception\LogicException`.
- On MySQL and MariaDB, a missing `IN` or `INOUT` argument, or an argument that the procedure does not have, throws an `Eyrie\Exception\InvalidArgumentException`.
- An error raised by the procedure throws the `\PDOException` of PDO.

See [`call()`](../api/database.md#call) in the API reference.

## Functions returning rows

A function returning the rows of a table (`RETURNS SETOF customers`) is queried as the table:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

The arguments are sent as parameters. The function must return the columns of the table of the entity. Only PostgreSQL has such functions: on MySQL, MariaDB and SQLite, `from()` with a `function` throws an `Eyrie\Exception\LogicException`.

## Raw SQL

For a statement that a query cannot express, three methods run SQL as written:

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // one row at a time
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Method | Returns |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | every row, as a list of lists: the values of each row in the order of the `SELECT`, as PDO returns them (no entity, no conversion of the results) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | a `Generator` of the same rows, one at a time |
| [`execute($sql, $params)`](../api/database.md#execute) | the number of affected rows, for a statement that returns none |

- Each parameter is written `?` in the SQL, and given in the `$params` list, in the same order. The values are bound by PDO, never concatenated into the SQL.
- A parameter is an `int`, a `float`, a `bool`, a `string`, `null`, or an object converted as in the queries: a date is written in the format that Eyrie stores (with its time zone on PostgreSQL, in UTC on MySQL, MariaDB and SQLite), an enum gives its value, a value object its stored value, and an object with `__toString()` its text. For a column of type `DATE`, give `$date->format('Y-m-d')`. An array throws an `Eyrie\Exception\InvalidArgumentException` (`A value of type array cannot be sent to the database`): give its values one by one, or encode it with `json_encode()`.
- `iterate()` does not copy the rows into a PHP array, but PostgreSQL sends the whole result to PDO before the first row, and so does MySQL. For a large result, a [`foreach` on a query](queries.md#reading-many-rows) reads it by batches instead.
- MySQL and MariaDB count the rows whose values changed, not the rows found, unless the connection was opened with `\Pdo\Mysql::ATTR_FOUND_ROWS`, as the Symfony and Laravel bridges do (see [MySQL](mysql.md)).
- To get entities, use [`fromSql()`](queries.md#entities-from-raw-sql): the tenant, the soft delete and the filters apply to its rows.
- The SQL of these methods is not changed by Eyrie: the [filters](queries.md#filters-for-every-query), the [tenants and the soft delete](soft-delete-and-tenants.md) are **not** applied. Add their conditions yourself.
- The statements are given to the [query logger](#logging-the-statements), and run in the current transaction: wrap several of them in [`$db->transaction()`](writes.md#transactions) to make them atomic.
- A statement refused by the database throws the `\PDOException` of PDO.

For anything else, `$db->pdo` is the PDO connection itself, opened on first use when the database was given a closure. Prefer the methods above, which go through the logger, the reconnection of the workers and the detection of deadlocks; and never start a transaction on it, use `$db->transaction()`.

## Logging the statements

Every statement that Eyrie runs, from the queries, the writes and raw SQL, is given to a logger after it succeeded. A logger implements [`Eyrie\QueryLogger`](../api/extension.md#querylogger), and is passed to the constructor:

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` is the statement as sent to the database, `$params` the values of its parameters after conversion, and `$milliseconds` its duration. A statement that fails is not logged: it throws instead.

In Symfony, the bundle passes its own logger in debug mode, which feeds the [profiler](symfony.md#profiler). It passes none in production.

As an example, an adapter to a PSR-3 logger, which needs the `psr/log` package (not a dependency of Eyrie):

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## When to use a trigger

A trigger slows down every write of its table, and the PHP tests do not see its logic. Keep it for the integrity of the data, and the rules of the application in PHP.
