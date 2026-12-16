# ADR 0016: Functions, dates and groups

- **Status:** Accepted
- **Date:** 2026-12-15
- **Version:** 0.3.0

## Context

Closures only translate a few functions. The trial application ([benchmark](../benchmark.md#in-a-symfony-application)) could not list the ten best sellers, nor the sales by month, and DQL has functions that Eyrie lacks: `SUBSTRING`, `LOCATE`, `SQRT`, `DATE_ADD`, `DATE_SUB`, `DATE_DIFF`.

A closure must keep the meaning it has in PHP ([ADR 0001](0001-positioning.md), principle 3). That is the difficulty: PHP and PostgreSQL disagree on many details, above all on dates.

## Decision

### Text and numbers

The functions are the ones of PHP. When PHP has a byte and a character version, only the character one is translated, as PostgreSQL works on characters: `substr()` is refused with a message naming `mb_substr()`.

| PHP | PostgreSQL | DQL |
|---|---|---|
| `mb_substr($s, $start, $length)` | `SUBSTRING(s FROM start + 1 FOR length)`; a negative start is `RIGHT()` | `SUBSTRING` |
| `mb_strpos($s, $text)` | `NULLIF(POSITION(text IN s), 0) - 1`, where `false` is `NULL`: `=== false` becomes `IS NULL` | `LOCATE` |
| `sqrt($x)` | `SQRT(x)` | `SQRT` |
| `trim()`, `ltrim()`, `rtrim()` | `BTRIM()`, `LTRIM()`, `RTRIM()` with the characters that PHP removes, or the given ones | `TRIM` |

`trim()` is a correction: the SQL `TRIM()` used until now only removes spaces, and keeps the tabs and line breaks that PHP removes.

### Dates

The methods of `\DateTimeImmutable`, on a date property:

| PHP | Meaning | DQL |
|---|---|---|
| `$o->placedAt->modify('+1 month')`, with a number and `second`, `minute`, `hour`, `day`, `week`, `month` or `year` | Moves a date | `DATE_ADD`, `DATE_SUB` |
| `$o->placedAt->diff($date)->days` | Number of full days between two dates | `DATE_DIFF` |
| `$o->placedAt->format('Y-m')` | Text of a date, to group or to select | none |
| `$o->placedAt->setTimezone($zone)` | Changes the time zone of the calls that follow | none |

1. **The time zone is the one of PHP:** `date_default_timezone_get()`, sent as a parameter with each statement: `placed_at AT TIME ZONE ?`. The setting of the PostgreSQL session does not matter. For the same reason, the dates of the loaded entities are in this time zone, instead of the one of the session: the same instants, but `format()` gives the same text in PHP and in SQL.
2. **Months overflow as in PHP:** January 31 plus one month is March 3 in PHP, and February 28 in PostgreSQL. Months and years are added to the start of the month, then the rest of the date: `date_trunc('month', d) + interval + (d - date_trunc('month', d))`.
3. **Every unit is added to the local time,** hours and minutes included, as PHP does: the evening before summer time ends, `+5 hours` is five hours later on the clock, and six in duration.
4. **Only what has the same result is translated.** `modify('first day of next month')`, or a letter of `format()` without equivalent, is refused when the closure is translated. The pattern of `format()` must be a literal.

These formulas were compared with PHP in the `Europe/Paris` time zone: `modify()` on 200,000 random dates with ten durations, on PHP 8.4, 8.5 and 8.6; `format()` and `diff()->days` on 20,000 pairs, on PHP 8.5. `format()` and `diff()->days` are identical. So is `modify()`, except around the hour that is repeated when summer time ends: the same local time then names two instants, and PHP and PostgreSQL do not always choose the same one (about one date in 10,000). Adding one month directly differed on 2% of the dates.

`CURRENT_DATE` and others have no equivalent: `new \DateTimeImmutable()` in a closure is already computed by PHP, with the clock of the application.

### Ordering and filtering groups

`groupBy()` returns a `Groups<S>` object, whose closures receive the result of each group, as they would in PHP on the list of results:

```php
$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)              // rows: WHERE
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)                             // groups: HAVING
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();

$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'total'))],
)->toList();
```

1. The grouped query becomes a derived table, `SELECT * FROM (SELECT ... GROUP BY 1) g WHERE ... ORDER BY ...`: an aggregate is written once, with its parameters.
2. A closure reads the result by property, when it is a promoted parameter of the constructor, by key for an array, or directly for a single value. Anything else computed by the constructor is unknown to SQL, and refused.
3. Groups with equal values stay ordered by key, as `usort()` would leave them.

A separate class, rather than `Query`: `where()` would otherwise mean two things depending on its place, and static analysis could not know what its closure receives.

## Consequences

- **Breaking:** `groupBy()` no longer returns a `Query`. A `where()` written after it filtered the rows, and now filters the groups: static analysis reports it, as its closure receives another type.
- **Breaking:** the dates of the entities change time zone when the one of PHP is not the one of PostgreSQL.
- The oracle of the integration tests compares each function with PHP, as for `null` ([ADR 0006](0006-null-semantics.md)).
- A `format()` or a `modify()` on a column in `where()` cannot use an index on this column. The guides will show the equivalent range: `$o->placedAt >= $start && $o->placedAt < $end`.
- `strtolower()` and `strtoupper()` are translated as their `mb_` versions: in PHP, they only change the ASCII letters.
- The subqueries on an entity without a relation (`ALL`, `ANY`, `IN (SELECT ...)` in DQL) came with [ADR 0019](0019-streaming-locks-and-subqueries.md).
