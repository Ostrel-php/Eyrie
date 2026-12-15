# ADR 0012: Aggregates

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Pagination needs a total, reports need sums and groups. LINQ offers `Count()`, `Sum()` and `GroupBy()` with a `IGrouping<TKey, T>` type. PHP has no such type, but it has functions that aggregate arrays: `count()`, `array_sum()`, `min()`, `max()`, `array_column()` and `array_map()`.

## Decision

1. **Aggregates of a query** are methods that run it: `count()`, `any()`, `sum()`, `average()`, `min()` and `max()`. They keep `where()`, `take()` and `skip()`, through a subquery: `SELECT SUM(v) FROM (SELECT ... AS v FROM ... LIMIT ...) s`.
2. **Results follow PHP:** `sum()` returns `0` without rows, as `array_sum([])`; `average()` returns a `float`; `min()` and `max()` keep the PHP type of a property, such as a date.
3. **`groupBy($key, $result)`** takes the key closure and a result closure receiving the key and the rows of the group, typed `non-empty-list<E>`. The result closure aggregates the rows with the PHP functions above, which become `COUNT(*)`, `SUM()`, `MIN()` and `MAX()`. Given the same groups in memory, it returns the same results: the integration tests compare both.
4. The groups are ordered by key: `SELECT key, ... GROUP BY 1 ORDER BY 1`. Since 0.3.0, they can be ordered and filtered by their result ([ADR 0016](0016-functions-dates-and-groups.md)).
5. **A result keeps its PHP type:** PostgreSQL computes the sum of a `BIGINT`, the type of an `int` in the migrations, as a `NUMERIC`, which PDO returns as a string. The type of an aggregate and of a computation is deduced from its properties, and the value converted. The sum of values that are all `null` is `0`, as `array_sum()`.
6. **Division follows PHP:** `/` divides as floating point numbers, as `7 / 2` is `3.5` in PHP and `3` in SQL.

## Consequences

- No grouping type to learn: the result closure is plain PHP.
- The average of a group is written as in PHP: `array_sum(...) / count($rows)`.
- Not covered yet: composite keys.
