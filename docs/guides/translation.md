---
title: Translation rules
description: What a closure can contain, and how Eyrie translates it to SQL.
---

Eyrie reads the code of a closure and translates it to SQL. The closure is never called. This page lists what can be written in it: what applies to the entity must be in the tables below, and anything else throws an [`Eyrie\Exception\UntranslatableExpression`](#errors).

The translation happens when the query first runs (see [When the query runs](queries.md#when-the-query-runs)), when `toSql()` is called, or ahead of time by `$db->warm()` and the commands that call it. The result is cached: a closure is translated once per cache. The [PHPStan rule](code-tools.md#phpstan) and `eyrie:lint` translate the closures too, to report the errors before the code runs.

The SQL on this page is the one of PostgreSQL. MySQL, MariaDB and SQLite write the same operations in their own syntax, with the same result, except for the differences listed in [MySQL and MariaDB](mysql.md#what-differs-from-postgresql) and [SQLite](sqlite.md#what-differs-from-postgresql).

The examples read the `User` and `Order` entities of [Writing queries](queries.md#the-entities-of-this-page), with two more nullable properties on `User`: `public ?string $nickname` and `public ?int $bonus`.

## Operators

| PHP | SQL (PostgreSQL) |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` is `3.5`, as in PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Functions

These are the only PHP functions that can be applied to a value of the entity:

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` on the other databases |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, with the characters that PHP removes |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` when the text is not found, as in PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

The `%` and `_` characters of a `LIKE` value are escaped: `str_contains($u->email, '_')` looks for an underscore, not for any character. An empty `in_array()` list matches no row.

A text that depends on the entity is compared without `LIKE`: `str_contains($u->email, $u->firstName)` becomes `POSITION(first_name IN email) > 0`.

The list given to `in_array()` must not depend on the entity.

`array_any()`, `array_all()` and `count()` read collection relations, and `->` follows many-to-one relations: see [Relations](relations.md).

The functions of the application marked with `#[SqlFunction]` can be called too: see [Functions in closures](database.md#functions-in-closures).

### What is refused

Any other function, method or construct applied to the entity throws an `UntranslatableExpression`. The common ones:

| Refused | Write instead |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()`: `substr()` and `strpos()` count bytes, where the database counts characters |
| `round()`, `floor()`, `ceil()` | A `#[SqlFunction]`, or a computation in PHP after the query |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Nothing: the entity of a query is always of its class |
| `$u->fullName()`, a getter | The properties it reads, such as `$u->firstName . ' ' . $u->lastName` |

The [Rector rule](code-tools.md#rector) `TranslatableClosureRector` rewrites some of them automatically: `substr()`, `strpos()`, `isset()`, `is_null()` and a getter that returns a public property.

These restrictions only apply to what depends on the entity: see [Values computed in PHP](#values-computed-in-php).

## Dates

The methods of `DateTimeImmutable` can be called on a date:

| PHP | Meaning |
|---|---|
| `$o->placedAt->modify('+1 month')` | Moves a date: numbers with `second`, `minute`, `hour`, `day`, `week`, `month` or `year` |
| `$o->placedAt->diff($date)->days` | Number of full days between two dates |
| `$o->placedAt->format('Y-m')` | Text of a date. The pattern must be a literal |
| `$o->placedAt->setTimezone($zone)` | Changes the time zone of the calls that follow |

They give the result of PHP, in its default time zone, whatever the one of the database: one month after January 31 is March 3. The dates of the entities are in this time zone too.

A column without time zone (`TIMESTAMP`, `DATE`) must say it, with `#[Column(type: 'TIMESTAMP')]`. In `where()`, prefer a range such as `$o->placedAt >= $start && $o->placedAt < $end` to a `format()`: it can use an index.

## Values computed in PHP

A part of the closure that does not use the entity is computed in PHP when the query runs, then sent as a parameter. It can contain anything PHP allows:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Enums are sent as their value, and value objects as the value of their column. Dates are sent in the format of the database: `Y-m-d H:i:s.uP` on PostgreSQL, a text in UTC on [SQLite](sqlite.md#what-differs-from-postgresql), and a `DATETIME(6)` in UTC on [MySQL and MariaDB](mysql.md#what-differs-from-postgresql).

## Null values

Eyrie keeps the PHP behavior of `null`, which SQL does not follow by default:

- `$u->nickname === null` becomes `IS NULL`.
- `$u->nickname === $nickname` becomes `IS NULL` when `$nickname` is `null` at run time.
- `$u->nickname !== 'ada'` also matches the rows where `nickname` is `NULL`, as in PHP.
- A negation is the exact opposite of its condition: `!($u->nickname === 'ada')` and `!in_array($u->nickname, ['ada'])` also match the `NULL` rows. A `null` in the list of `in_array()` matches them too.
- Two nullable columns that are both `NULL` are equal.

Two exceptions:

- `<`, `<=`, `>` and `>=` are false when a side is `NULL`, while PHP says that `null < 5` is true. Test `null` explicitly when these rows matter: `$u->age === null || $u->age < 18`.
- A computation with `null` gives `null`, as in SQL, where PHP reads `null` as `0` or an empty string. With a `null` bonus, `$u->bonus + 1` is `NULL` in the database and `1` in PHP, and `$u->firstName . $u->nickname` is `NULL`. Choose the value with `??`: `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. See [ADR 0006](../adr/0006-null-semantics.md).

## The pipe operator

On PHP 8.5 and later, the pipe operator can be used in a closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

On PHP 8.6, a partial application can follow it too: `$u->email |> str_starts_with(?, 'admin')`.

## Errors

A closure that cannot be translated throws an `Eyrie\Exception\UntranslatableExpression` when it is translated: when the query first runs, or when `toSql()` or `warm()` is called. Building the query with `where()` does not throw. The message gives the expression, its file and its line. Like the other exceptions of Eyrie, it implements `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nothing is evaluated in memory instead: a query either runs in the database or fails. To find these errors before production, run `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) or [PHPStan](code-tools.md#phpstan) in CI. See also [Errors](errors.md) and the [exceptions reference](../api/exceptions.md#untranslatableexpression).

Current limits:

- The closure has exactly one parameter, and its body is a single expression (an arrow function, or a closure with a single `return`).
- Two queries on the same line cannot have different closures with the same operator, parameters and variables: PHP only tells the line of a closure. Put them on separate lines, or let [PHP-CS-Fixer or Rector](code-tools.md) do it.
