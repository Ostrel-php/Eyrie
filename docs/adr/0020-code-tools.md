# ADR 0020: Rules for PHPStan, PHP-CS-Fixer and Rector

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

A closure that cannot be translated fails when its query is built, or with `eyrie:lint`, which starts the application. A developer expects to see it in the editor, as any other error of a typed query.

Two queries on the same line can also hold closures that PHP does not tell apart ([ADR 0003](0003-closure-translation.md)). The error asks to put them on separate lines: a formatter can do it.

## Decision

1. **In the package,** as the other bridges ([ADR 0013](0013-integrations.md)): `Eyrie\Bridge\PhpStan`, `Eyrie\Bridge\PhpCsFixer` and `Eyrie\Bridge\Rector`. The three tools are development dependencies of Eyrie, and nothing loads these classes in an application.
2. **PHPStan: the engine of Eyrie, not a second one.** The rule translates the closures of the file with `Eyrie\Closure\Warmer`, as `eyrie:lint`, without writing the cache. A list of the supported functions, kept apart, would differ from the engine one day. PHPStan gives the type of the query: a `where()` of another library is left alone. The messages hold neither path nor line, so that a baseline stays valid when the code moves.
3. **Formatting: only when two calls with closures share a line.** The line is then broken before each call after `from()`. A query with one closure stays on its line, as its author wrote it: the rule prevents an error and leaves the style to the project.
4. **The same rule twice,** as a project uses either tool. PHP-CS-Fixer reads tokens and recognizes a query by the names of its methods. Rector has the types, and its own printer breaks the lines.

## Consequences

- PHPStan loads the entities with the autoloader of the project, as the extensions of Doctrine and Laravel do.
- The rule of PHPStan parses a second time the files that hold queries: up to 3 seconds for the 250 closures of the tests of Eyrie.
- Rector cannot break the line between a variable and its first call. `[$query->where(fn...), $query->where(fn...)]` stays ambiguous, and PHPStan reports it.
- Rector 2.9.3 is required: the earlier 2.9 versions fail when they print such a call.
- The rules are tested by running PHPStan and Rector themselves: both bring their own copy of PHP-Parser, which cannot be loaded with the one of the tests.
