# ADR 0005: Runtimes

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Like Ostrel ([Ostrel ADR 0004][ostrel-adr]), Eyrie must run on php-fpm and on FrankenPHP, including its worker mode, where one process serves many requests.

## Decision

1. **No state tied to a request** in Eyrie objects: `Database` can be created once per worker. The only static caches (entity metadata, hydrators, compiled closures) are immutable and bounded by the source code.
2. **CI matrix:** PHP 8.4, 8.5 and 8.6 by php-fpm, FrankenPHP and FrankenPHP worker mode. The tests run inside the runtime container, so FrankenPHP runtimes are tested with its thread-safe PHP build.
3. **HTTP smoke check** on each runtime, and in worker mode with a single worker: 101 requests with alternating parameters, each answer depending on its own request only, and the same memory usage before and after.

## Consequences

- A cache that could grow with the requests (for example, keyed by values) is not allowed.
- Database connections live as long as the worker: reconnection after a lost connection is still to be handled.

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0004-dual-runtime.md
