# Changelog

The format is based on [Keep a Changelog][keep-a-changelog], and Eyrie follows [Semantic Versioning][semver]. Before 1.0, a minor version may break the public API ([ADR 0014][adr-0014]).

## [0.1.0] - 2026-12-14

First version.

### Added

- **Queries:** closures translated to SQL: `where()`, `orderBy()`, `orderByDescending()`, `select()` into an object, an array or a value, `take()`, `skip()`, `toList()`, `first()` and `toSql()` (ADR 0003). PHP semantics of `null` (ADR 0006) and of the division, the pipe operator on PHP 8.5 and later.
- **Aggregates:** `count()`, `any()`, `sum()`, `average()`, `min()`, `max()`, and `groupBy()` with the aggregate functions of PHP (ADR 0012).
- **Dynamic queries:** `wherePath()` and `orderByPath()` for filters and sorts chosen at run time.
- **Relations:** many-to-one and one-to-many, navigation in closures with `->`, `array_any()`, `array_all()` and `count()`, loading with `include()`, without lazy loading (ADR 0009).
- **Writes:** `insert()`, `update()` and `delete()` of entities, set-based `delete()` and `update()` of queries, opt-in change tracking with `track()`, transactions with savepoints (ADR 0010).
- **Cache:** translated closures kept in memory and in PHP files read by opcache (ADR 0004), warmed up from the source with `Database::warm()`.
- **Symfony:** `EyrieBundle`, with the cache warm-up, `eyrie:lint` and a profiler panel (ADR 0013).
- **Laravel:** `EyrieServiceProvider`, with `eyrie:warm` and `eyrie:clear` run by `optimize` and `optimize:clear` (ADR 0013).
- **Ostrel:** `QueryPaginator` and `QueryFilter` for the lists of an Ostrel API (ADR 0013).
- PHP 8.4, 8.5 and 8.6 on php-fpm, FrankenPHP and FrankenPHP worker mode (ADR 0002, ADR 0005).

[0.1.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.1.0
[keep-a-changelog]: https://keepachangelog.com/en/1.1.0/
[semver]: https://semver.org/spec/v2.0.0.html
[adr-0014]: docs/adr/0014-public-api-and-compatibility.md
