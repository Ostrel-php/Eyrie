# ADR 0017: Functions, procedures and triggers of the database

- **Status:** Accepted
- **Date:** 2026-12-15
- **Version:** 0.4.0

## Context

Some rules are better kept by the database: a total that must stay right whatever writes the row, an audit table, a heavy computation close to the data. With Doctrine, this code lives apart: its SQL is buried in a migration, the entity does not show that a trigger changes it, and an object in memory keeps the old value.

The [Trigger Mapping Bundle][article] answers a part of it for Doctrine: an attribute on the entity names the trigger, and commands compare it with the database. It does not compare the body of the functions, and does not deal with stored procedures, nor with reading back what a trigger computed.

## Decision

### The SQL is in files

Functions and procedures are written in `.sql` files, in a `database/` directory (`functions` in the configuration), one `CREATE OR REPLACE` statement for each:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

These files are the current state, as the entities are for the tables. They are SQL, as the migrations ([ADR 0015](0015-schema-management.md)): an editor highlights them, and they can be run by hand.

### Triggers are declared on the entity

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    #[Generated]
    public private(set) int $total;
    // ...
}
```

Eyrie writes the `CREATE TRIGGER`: the options are `before` or `after` with the operations, `function`, `name` (by default, the one of the function), `when` for a SQL condition, and `each` (`row` by default, or `statement`). Reading the entity is enough to know that a trigger exists, and where its code is.

### A change is detected by PostgreSQL itself

`eyrie:migrations:generate` and `eyrie:schema:check` run the files and the triggers in a transaction that is always rolled back, and compare `pg_get_functiondef()` and `pg_get_triggerdef()` before and after. Nothing has to parse SQL, and everything counts: the body, the type of the arguments, the options. The files that fail are tried again after the others: one can use a function of another, whatever their names. What still fails is reported with the error of PostgreSQL.

What changed is copied into the next migration, after the tables that it may use. An object that was created by a generated migration and has no file any more is proposed for removal, as a comment, like a table without an entity. `ignored_tables` does not apply to them; a new `ignored_functions` does.

This was checked on PostgreSQL 18: a new function, a changed body and a changed trigger are each detected alone, an unchanged one is not, and nothing remains after the rollback.

### The values computed by the database are read back

`#[Generated]` marks a property that the application never writes. `insert()`, `update()` and `save()` add it to their `RETURNING` clause, and the entity is up to date without another query.

With an expression, `#[Generated('unit_price * quantity')]`, the migrations create a `GENERATED ALWAYS AS (...) STORED` column: for a computation from the same row, no trigger is needed.

`RETURNING` sees the work of a `BEFORE` trigger. What an `AFTER` trigger changes is not visible to the statement that fired it: the entity must be loaded again.

### Functions in closures

A PHP function names the one of the database:

```php
final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

1. Its signature gives the types to the IDE, to static analysis and to Eyrie, which converts the result.
2. It is never called by a query. Its body is free: the same computation in PHP keeps the closure usable on loaded entities.
3. `#[SqlFunction(expression: '{0} ILIKE {1}')]` covers what is not a function in SQL, such as an operator. It is the equivalent of the custom functions of DQL, without a class to write for each.

### Procedures and functions returning rows

```php
$result = $db->call('close_month', 2026, 3);                                    // CALL close_month(?, ?)
$inactive = $db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                                                 // FROM inactive_customers(?) t0
```

`call()` returns the `INOUT` and `OUT` parameters by name. A function returning the rows of a table is queried as the table itself: filtered, ordered, loaded as entities.

## Consequences

- Triggers need PostgreSQL 14, the first version with `CREATE OR REPLACE TRIGGER`.
- The new tables and columns are created in the cancelled transaction, for the functions that use them, but not the indexes nor the changes of type, which may take long on a large table.
- The attributes `#[Trigger]`, `#[Generated]` and `#[SqlFunction]`, and the `database/` directory, enter the public API ([ADR 0014](0014-public-api-and-compatibility.md)).
- The check needs the right to create functions and triggers, and locks the tables of the triggers for the time of its transaction: it is meant for development and CI, not for production under load.
- PostgreSQL refuses to change the return type of a function with `CREATE OR REPLACE`, and names the function to drop: the migration starts with this `DROP FUNCTION`. It fails when something else depends on the function, which is left to the developer.
- A procedure that commits by itself cannot run in `transaction()`: PostgreSQL refuses it.
- A trigger slows down every write of its table, and its logic is out of reach of the PHP tests: the guide will advise it for the integrity of the data, not for the rules of the application.
- MySQL and SQLite need their own version of this: their triggers hold their code, instead of calling a function.

[article]: https://les-tilleuls.coop/blog/symfony-doctrine-et-triggers-sql-une-tentative-de-reconciliation
