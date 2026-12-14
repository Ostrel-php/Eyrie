# ADR 0011: Statement execution

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

The benchmark against Doctrine ([benchmark](../benchmark.md)) showed two costs outside the translation of queries:

- `PDOStatement::fetchAll()` copies the whole result into a PHP array before hydration: with projections, the rows and the objects are in memory at the same time.
- By default, PDO prepares each PostgreSQL statement on the server, then executes it: two round trips, while each statement is run once.

## Decision

1. **Rows are streamed:** `Database::iterate()` yields the rows one by one, and queries hydrate them as they come.
2. **No server-side prepare on PostgreSQL:** statements are sent with `Pdo\Pgsql::ATTR_DISABLE_PREPARES`, so that the query and its parameters go in one round trip (`PQexecParams`). Parameters are still sent separately from the SQL: this does not open the door to SQL injection.

## Consequences

- Reading 1,000 projections uses as much memory as Doctrine, instead of twice as much.
- Prepared statements reused many times in a loop would benefit from server-side preparation: Eyrie does not offer them yet.
- Eyrie requires the `pdo_pgsql` extension until other databases are supported.
