# ADR 0013: Integrations

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Eyrie is used in Symfony applications, Ostrel APIs and Laravel applications. Each framework needs the `Database` service, the warm-up of the query cache on deployment, and its own tools. The core must stay usable without any framework.

## Decision

1. **One package, optional bridges,** as the Doctrine bridge of Ostrel: `Eyrie\Bridge\Symfony`, `Eyrie\Bridge\Laravel` and `Eyrie\Bridge\Ostrel` live in this repository. Symfony, Laravel and Ostrel are development dependencies only, and composer-require-checker lists their symbols as optional.
2. **Warm-up from the source:** `Eyrie\Closure\Warmer` finds the closures written directly as arguments of a query operator, whose parameter is typed with an entity, and translates them with the same cache keys as at run time. Their errors make a lint of every query, for CI.
3. **Symfony:** `EyrieBundle` registers `Database` from `DATABASE_URL`, warms the cache on `cache:warmup`, adds `eyrie:lint`, and a profiler panel in debug through the `QueryLogger` interface of the core.
4. **Laravel:** `EyrieServiceProvider`, discovered by Composer, registers `Database` as a singleton from a `pgsql` connection of `config/database.php`, and adds `eyrie:warm` and `eyrie:clear`, run by `php artisan optimize` and `optimize:clear`. Its tests run on `laravel/framework` directly: Orchestra Testbench 11 does not accept PHPUnit 13.5.
5. **Ostrel:** `QueryPaginator` and `QueryFilter` mirror the Doctrine bridge of Ostrel and take the same filter DTOs. Sorts and filters chosen by a client are not closures of the code: `Query::orderByPath()` and `Query::wherePath()` build the expression tree directly from a path checked against the mapping.
6. **Flex recipe:** as for Ostrel ([Ostrel ADR 0015][ostrel-adr]), the license (MPL-2.0) excludes the contributed recipes of Symfony, so the recipe is published in a repository that applications declare: [Ostrel-php/eyrie-recipes][recipes]. Its sources are in `recipe/`, tested against the configuration of the bundle, and compiled by `make recipe`. It registers the bundle, and creates `config/packages/eyrie.yaml` with the default options as comments, so that they follow the bundle. `DATABASE_URL` is only shown as a comment in `.env`: an active value, written after the one of DoctrineBundle, would replace it.

## Consequences

- One version and one changelog for the core and its bridges.
- A bridge may need a newer version of its framework than the others: the constraints are checked by the lowest dependencies job of the CI.
- The migration commands ([ADR 0015](0015-schema-management.md)) are written once, in `Eyrie\Bridge\Console`, on the console of Symfony that Laravel extends.
- The cursor pagination of Ostrel and its nested filter objects came with [ADR 0019](0019-streaming-locks-and-subqueries.md).
- The connection is opened by the first statement, not by the creation of `Database`: the profiler creates it on every page, and a page without queries must work when the database is down, or not configured yet as after the recipe.

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0015-feature-toggles-and-flex-recipe.md
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
