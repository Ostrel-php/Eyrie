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
4. An empty `in_array()` list matches no row, and its negation matches every row.

The integration tests check this with an oracle: each predicate must return the same rows in SQL as `array_filter()` with the same closure on the loaded entities.

## Consequences

- `IS NOT DISTINCT FROM`, which PostgreSQL cannot serve from an index, is not used: the SQL depends on the value instead.
- Not covered yet: the negation of an expression involving a nullable column (`!($u->nickname === 'ada')`), and comparisons between two nullable columns.
