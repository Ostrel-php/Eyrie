---
title: Translation rules
description: What a closure can contain, and how Eyrie translates it to SQL.
---

Eyrie reads the code of a closure and translates it to SQL. The closure is never called. This page lists what can be written in it.

## Operators

| PHP | SQL |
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

| PHP | SQL |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(...)` |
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

`substr()` and `strpos()` count bytes, where the database counts characters: they are refused, use their `mb_` version.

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

Enums are sent as their value, and dates as `Y-m-d H:i:s.uP` strings.

## Null values

Eyrie keeps the PHP behavior of `null`, which SQL does not follow by default:

- `$u->nickname === null` becomes `IS NULL`.
- `$u->nickname === $nickname` becomes `IS NULL` when `$nickname` is `null` at run time.
- `$u->nickname !== 'ada'` also matches the rows where `nickname` is `NULL`, as in PHP.
- A negation is the exact opposite of its condition: `!($u->nickname === 'ada')` and `!in_array($u->nickname, ['ada'])` also match the `NULL` rows. A `null` in the list of `in_array()` matches them too.
- Two nullable columns that are both `NULL` are equal.

One exception: `<`, `<=`, `>` and `>=` are false when a side is `NULL`, while PHP says that `null < 5` is true. Test `null` explicitly when these rows matter: `$u->age === null || $u->age < 18`.

## The pipe operator

On PHP 8.5 and later, the pipe operator can be used in a closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

On PHP 8.6, a partial application can follow it too: `$u->email |> str_starts_with(?, 'admin')`.

## Errors

A closure that cannot be translated throws an `Eyrie\Exception\UntranslatableExpression` the first time the query is built, with the expression, its file and its line. Like the other exceptions of Eyrie, it implements `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nothing is evaluated in memory instead: a query either runs in the database or fails.

Current limits:

- The closure has exactly one parameter, and its body is a single expression (an arrow function, or a closure with a single `return`).
- Two queries on the same line cannot have different closures with the same operator, parameters and variables: PHP only tells the line of a closure. Put them on separate lines, or let [PHP-CS-Fixer or Rector](code-tools.md) do it.
