---
title: Functions and triggers
description: Keep functions, procedures and triggers of PostgreSQL with the code, and use them from the entities and the queries.
---

Some rules are better kept by the database, such as a total that must stay right whatever writes the row. Eyrie keeps their SQL in your project, follows their changes in the migrations, and lets entities and closures use them.

This page shows the SQL of PostgreSQL. [On MySQL](mysql.md#functions-procedures-and-triggers), the files are written in another way; SQLite has no stored code.

## Functions and procedures

Write each one in an `.sql` file of the `database/` directory (`functions` in the configuration), with `CREATE OR REPLACE`:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` runs these files in a transaction that it cancels, and asks PostgreSQL what changed: a new function, or another body, goes to the next migration. `eyrie:schema:check` does the same in CI. A file can use a function of another one, whatever their names. Do not run these commands on a production database under load: they lock the tables of the triggers for a moment.

When the file of a function disappears, the next migration proposes to drop it, as a comment. `ignored_functions` lists the ones to keep.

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

A query never calls the PHP body: it can throw, or do the same computation, for the closures that you also use on loaded entities. `expression` covers the operators, with the arguments by position.

## Procedures

`call()` runs a procedure, and returns its `OUT` and `INOUT` parameters by name:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Functions returning rows

A function returning the rows of a table (`RETURNS SETOF customers`) is queried as the table:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## When to use a trigger

A trigger slows down every write of its table, and the PHP tests do not see its logic. Keep it for the integrity of the data, and the rules of the application in PHP.
