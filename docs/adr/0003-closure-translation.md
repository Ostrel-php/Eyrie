# ADR 0003: Closure translation

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

C# compiles a lambda passed as `Expression<Func<T, bool>>` into an expression tree. PHP has nothing similar: a closure is compiled code. Three ways to get a tree were considered:

| Approach | Syntax | Rejected because |
|---|---|---|
| Recording proxies passed to the closure | `fn($u) => $u->age->gt(18)` | PHP has no operator overloading: `>`, `&&` and `===` are lost, which brings back a query builder |
| Query language in strings | `'u.age > :min'` | What Eyrie exists to remove |
| **Reading the source of the closure** | `fn(User $u) => $u->age > $min` | Kept |

## Decision

### From closure to tree

1. `ReflectionFunction` gives the file and the lines of the closure. The file is parsed with [nikic/php-parser][php-parser], with its names resolved.
2. The closure node is the arrow function or closure on these lines, with the same parameter names. When several match, Eyrie keeps the one passed to the calling operator (`where`, `orderBy`, `select`), then the one capturing the same variables. Identical closures are interchangeable. The closures of one chain, `->where(fn...)->where(fn...)`, are told apart by their order in the query, which holds exactly as many of them. Otherwise, the query throws and asks to put the closures on separate lines: reflection gives the line of a closure, never its column.
3. The body must be a single expression: an arrow function, or a closure with a single `return`.
4. The body is converted to a database-independent expression tree (`Eyrie\Expression`): members of the parameter, operators, canonical functions (`startsWith`, `in`, `lower`...), conditionals and projections.

### Values computed in PHP

A subtree that does not use the parameter of the closure (a variable, a constant, `new DateTimeImmutable(...)`, `$this->limit`, a method call) is not translated: it becomes a slot, computed in PHP when the query runs and sent as a parameter. Its code is printed, with captured variables rewritten as `$__v['name']`, into a generated extractor function, bound to the scope of the closure when it uses `$this`, `self` or `static`. Entity Framework calls this step "funcletization".

### Failures

An expression that is neither translatable nor independent of the parameter throws `UntranslatableExpression` with the expression, file and line. Eyrie never evaluates a query in memory instead: Entity Framework Core removed this "client evaluation" in version 3 because it hid full table scans.

## Consequences

- Queries are plain PHP, understood by IDEs and static analysis.
- The source files must be deployed with the application, or the translations warmed into the cache before deployment ([ADR 0004](0004-query-cache.md)).
- Closures created by `eval()` cannot be translated.
- Parsing costs a few milliseconds per closure: it must happen once ([ADR 0004](0004-query-cache.md)).

[php-parser]: https://github.com/nikic/PHP-Parser
