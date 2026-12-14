# ADR 0001: Positioning

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Doctrine ORM is the default ORM of the Symfony ecosystem. Its users, including Ostrel's, face recurring costs:

- queries are written in DQL strings or with a query builder: no autocompletion, no refactoring, errors found at run time;
- every loaded entity is tracked by the unit of work, and `flush()` compares all of them;
- full object hydration is the default, and projections into DTOs are verbose;
- lazy loading hides N+1 queries.

LINQ to Entities (.NET) solved the first point by letting developers write queries as lambdas of the host language, compiled to expression trees and translated to SQL.

## Decision

Eyrie is an ORM for PHP where queries are plain PHP closures, translated to SQL:

```php
$db->from(User::class)->where(fn(User $u) => $u->age >= $min)->select(fn(User $u) => new UserView($u->id, $u->email));
```

Guiding principles:

1. **Queries are PHP:** the IDE and static analysis understand them. No query language in strings.
2. **Explicit failures:** what cannot be translated throws with its file and line. Nothing is silently evaluated in memory.
3. **PHP semantics kept:** a query returns the rows the same closure would keep in PHP.
4. **Fast by default:** no change tracking for reads, projections as a first-class feature, translations cached.
5. **Runtime agnostic:** php-fpm, FrankenPHP and its worker mode ([ADR 0005](0005-runtimes.md)).
6. **Database independent core:** the expression tree does not know SQL, so that a document mapper (ODM) can reuse it later.

Eyrie is part of the Ostrel ecosystem: same PHP version strategy, runtimes, license, tooling and documentation layout.

## Consequences

- PHP has no expression trees: Eyrie must read the source code of closures ([ADR 0003](0003-closure-translation.md)).
- An ORM is only usable with relations and writes: both are required before a first release.
- The performance promise must be measured against Doctrine.
