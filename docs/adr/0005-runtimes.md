# ADR 0005: Runtimes

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Like Ostrel ([Ostrel ADR 0004][ostrel-adr]), Eyrie must run on php-fpm and on FrankenPHP, including its worker mode, where one process serves many requests.

## Decision

1. **No state tied to a request** in Eyrie objects: `Database` can be created once per worker. The only static caches (entity metadata, hydrators, compiled closures) are immutable and bounded by the source code.
2. **CI matrix:** PHP 8.4, 8.5 and 8.6 by php-fpm, FrankenPHP and FrankenPHP worker mode. The tests run inside the runtime container, so FrankenPHP runtimes are tested with its thread-safe PHP build.
3. **HTTP smoke check** on each runtime, and in worker mode with a single worker: 101 requests with alternating parameters, each answer depending on its own request only, and the same memory usage before and after.
4. **Lost connections:** `Database` accepts a closure creating the connection. Outside a transaction, the connection is checked with `SELECT 1` before a statement that follows one second of inactivity or a failed statement, and opened again when the check fails.

Running the failed statement again, as Laravel does, was rejected: a write whose answer was lost may have been committed. A check costs one round trip after an idle second, nothing on a busy worker, and is the same for reads, writes and transactions.

### Persistent connections on php-fpm (0.3.0)

On php-fpm, each request opens its connection: 5 ms measured in the trial application, more than the work of the ORM on most pages. With `persistent: true` in the configuration of the bridges, or `PDO::ATTR_PERSISTENT` in the closure given to `Database`, a process keeps its connection for the next request.

PDO rolls back an open transaction between two requests, but keeps everything else, such as a `SET`, and does not notice that the server closed the connection. Eyrie sends `DISCARD ALL` when it takes a persistent connection: one round trip, 0.2 ms, both resets the session and checks the connection, which is opened again when it is lost. Both were checked on php 8.5.

It stays an option, off by default: PostgreSQL then keeps one connection for each php-fpm process, which its `max_connections` must allow.

## Consequences

- A cache that could grow with the requests (for example, keyed by values) is not allowed.
- A connection lost less than a second after its last use makes one statement fail; the next one runs on a new connection.
- A transaction never continues on another connection. Eyrie does not see the end of a transaction opened on the `PDO` object itself: `Database::transaction()` is the supported way.

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0004-dual-runtime.md
