# ADR 0004: Query cache

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Translating a closure parses its source file: about 5 ms. A request builds queries from the same closures again and again, on runtimes that keep nothing between requests (php-fpm, FrankenPHP classic mode) or everything (worker mode).

## Decision

1. **Key:** the location of the closure (file, lines, parameters, names of captured variables), the purpose (`where`, `order`, `select`) and the entity. Nothing is parsed to compute it.
2. **Compiled artifact:** the SQL fragment as "parts" (static SQL, or instructions rendered at run time from a captured value, such as `= ?` or `IS NULL`, and `= ANY(?)` for the lists), the projection plan, and the extractor of captured values.
3. **Two levels:**
   - memory, for the life of the process: across requests in worker mode. Bounded by the number of closures in the source code, so it cannot grow without limit;
   - a PHP file per closure in the cache directory, shared by every process and kept in shared memory by opcache.
4. **Writes are atomic** (temporary file and rename), as several processes may compile the same closure at once.
5. **`autoReload`** (on by default) translates a closure again when its source file changed. It is turned off in production, where the cache directory is cleared on deployment.
6. The parser is not kept after a translation: in worker mode, its syntax trees would stay in memory.

Measured cost to build a query with four closures: about 4 µs from memory, 13 µs from the file cache.

## Consequences

- The first request using a closure pays the translation; a cache warmer will remove this cost at deployment.
- One file per closure means one include per closure on php-fpm: one file per source file is a possible optimization.
