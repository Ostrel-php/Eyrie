# Eyrie Roadmap

## Phase 0: Spike

- [x] Positioning ([ADR 0001](adr/0001-positioning.md))
- [x] Closure translation: source parsing, expression tree, values computed in PHP ([ADR 0003](adr/0003-closure-translation.md))
- [x] Operators: `where`, `orderBy`, `orderByDescending`, `select`, `take`, `skip`, `toList`, `first`, `toSql`
- [x] PHP null semantics, checked by an oracle against `array_filter()` ([ADR 0006](adr/0006-null-semantics.md))
- [x] Query cache: memory and opcache-backed files ([ADR 0004](adr/0004-query-cache.md))
- [x] Pipe operator in closures (PHP 8.5+)

## Phase 1: Foundations

- [x] PHP version strategy ([ADR 0002](adr/0002-php-version-strategy.md))
- [x] Runtimes: php-fpm, FrankenPHP, FrankenPHP worker mode ([ADR 0005](adr/0005-runtimes.md))
- [x] Name, logo and `ostrel-php/eyrie` package, MPL-2.0 license ([ADR 0008](adr/0008-license.md))
- [x] README and documentation site in six languages ([ADR 0007](adr/0007-documentation.md))
- [x] CI: tests by PHP version and runtime, lowest dependencies, php-cs-fixer, PHPStan max, composer-require-checker

## Phase 2: Relations

- [x] Mapping of relations: many-to-one, one-to-many ([ADR 0009](adr/0009-relations.md))
- [x] Navigation in closures: joins for a related entity, `array_any()`, `array_all()` and `count()` for a collection
- [x] Loading with `include()`; no lazy loading, so no hidden N+1 queries
- [x] `include()` through a collection
- [x] Many-to-many and one-to-one relations

## Phase 3: Writes

- [x] Insert, update and delete of entities ([ADR 0010](adr/0010-writes.md))
- [x] Set-based `delete()` and `update()` on queries
- [x] Opt-in change tracking of chosen entities
- [x] Transactions, with savepoints when nested
- [x] Optimistic locking
- [x] Batch inserts

## Phase 4: Performance

- [x] Benchmark against Doctrine ORM: query building, hydration, relations, writes, memory ([results](benchmark.md))
- [x] Rows streamed, one round trip per statement on PostgreSQL ([ADR 0011](adr/0011-statement-execution.md))
- [x] Cache warm-up: translate every closure before deployment, and report those that cannot be translated

## Phase 5: First release

- [x] Aggregates: `count()`, `any()`, `sum()`, `min()`, `max()`, `average()`, `groupBy()` ([ADR 0012](adr/0012-aggregates.md))
- [x] Symfony bundle: `Database` service, cache warm-up, `eyrie:lint`, profiler panel ([ADR 0013](adr/0013-integrations.md))
- [x] Laravel service provider: `Database` singleton, `eyrie:warm` in `optimize`
- [x] Ostrel bridge: pagination, filters and sorting, with `wherePath()` and `orderByPath()`
- [x] Public API and compatibility promise ([ADR 0014](adr/0014-public-api-and-compatibility.md))
- [x] Release 0.1.0: tag and GitHub release
- [x] Publication on [Packagist](https://packagist.org/packages/ostrel-php/eyrie)

## Phase 6: Schema and second release

- [x] Backward compatibility check in CI, against the last tag
- [x] Negations and `null`, text functions between two columns, lists of any size, lost connections of workers
- [x] Schema management without Doctrine: SQL migrations generated from the entities, and a check of the database in CI ([ADR 0015](adr/0015-schema-management.md))
- [x] Release 0.2.0

## Next

- [ ] Ostrel cursor pagination, nested filter objects
- [x] Symfony Flex recipe, in [its own repository](https://github.com/Ostrel-php/eyrie-recipes) ([ADR 0013](adr/0013-integrations.md))

Later: PHPStan extension reporting untranslatable closures, MySQL and SQLite, a document mapper (ODM) for MongoDB.
