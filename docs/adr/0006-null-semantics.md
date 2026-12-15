# ADR 0006: Null semantics

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

PHP and SQL disagree on `null`. In PHP, `null === null` is true and `null !== 'ada'` is true. In SQL, `NULL = NULL` and `NULL <> 'ada'` are unknown, so these rows are filtered out. A query translated naively would not return the rows its closure keeps in PHP.

## Decision

Eyrie keeps the PHP semantics ([ADR 0001](0001-positioning.md), principle 3):

1. A comparison with the `null` literal becomes `IS NULL` or `IS NOT NULL`.
2. A comparison with a captured value is rendered when the query runs: `IS NULL` when the value is `null`, `= ?` otherwise. The cached SQL stays the same for both.
3. `!==` and `!=` between a nullable column and a value also keep the `NULL` rows: `(column <> ? OR column IS NULL)`.
4. An empty `in_array()` list matches no row, and its negation matches every row. A `null` in the list matches the `NULL` rows: `(column = ANY(?) OR column IS NULL)`.
5. A condition is true in SQL exactly when it is true in PHP; unknown then counts as false. Where the difference between unknown and false matters, it is removed: a negation becomes `(...) IS NOT TRUE`, and a condition used as a value (selected, assigned, compared) becomes `(...) IS TRUE`. This is only done when a nullable column or a captured `null` can make the condition unknown: otherwise `NOT (...)` is kept, which an index can serve.
6. Two nullable columns are compared with `IS NOT DISTINCT FROM` and `IS DISTINCT FROM`.
7. Exception: an ordering comparison (`<`, `<=`, `>`, `>=`) with `null` is false, and its negation true, as in LINQ to Entities. PHP compares `null` as `false` or `''`, so that `null < 5` is true: a filter such as `endsAt < now` would return the rows without an end, which is rarely meant, and could not use an index.

The integration tests check this with an oracle: each predicate must return the same rows in SQL as `array_filter()` with the same closure on the loaded entities.

## Consequences

- `IS NOT DISTINCT FROM`, which PostgreSQL cannot serve from an index, is not used with a captured value: the SQL depends on the value instead.
- Not covered: a computation with `null` is `null`, as in SQL, while PHP reads `null` as `0` or `''` (`$u->firstName.$u->nickname`). Use `??` to choose the value.
