# ADR 0014: Public API and compatibility

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Eyrie publishes its first version, 0.1.0. Applications need to know what they can rely on, as in Ostrel ([Ostrel ADR 0021][ostrel-adr]).

## Decision

### Public API

The public API is what the user documentation describes:

| Area | Covered |
|---|---|
| Querying | `Database`, `Query`, `Groups` and `Tracker`: their public methods and arguments |
| Mapping | The attributes `Entity`, `Column`, `PrimaryKey`, `Version`, `ForeignKey`, `ReferencedBy`, `LinkedBy`, `Index`, `Unique`, `Generated`, `Trigger`, `SqlFunction` and `ValueObject` |
| Schema | `Eyrie\Schema\Migrations`, the format and the names of the migrations, `vendor/bin/eyrie` and its `eyrie.php` file |
| Translation | What a closure may contain ([translation rules](../guides/translation.md)), and the exceptions `UntranslatableExpression`, `MappingException`, `StaleEntityException` and `MigrationException` |
| Extension | The `QueryLogger` interface |
| Bridges | `EyrieBundle` and its configuration, `EyrieServiceProvider` and its configuration, the commands `eyrie:lint`, `eyrie:warm`, `eyrie:clear`, `eyrie:migrations:*` and `eyrie:schema:check`, `QueryPaginator`, `QueryFilter` and `ConnectionFactory` |
| Code tools | `extension.neon` and the `eyrie.untranslatable` identifier, `OneQueryClosurePerLineFixer` and its name, `OneQueryClosurePerLineRector` |

Everything else is marked `@internal`: the expression tree, the parser, the compiler and its cache format, the SQL translator, the hydrator, the persister and the classes behind the commands and the profiler. PHPStan reports their use in applications.

Not covered: the generated SQL, which may improve in any version, the content of the cache directory, the profiler panel, and error messages.

### Compatibility rules

Before 1.0, a minor version may break the public API: each break is listed in the changelog under "Changed" or "Removed", with the change to make. From 1.0, the rules of Ostrel apply: no break in minor and patch versions, a deprecation for one minor version before a removal in a major version, and an `UPGRADE-x.0.md` for each major version.

### Checks

From the first tag, the quality job of the CI runs `roave/backward-compatibility-check` against the last tag (`make bc`), warning before 1.0 and blocking from 1.0. The lowest dependencies job already checks the declared minimum versions.

roave only reads SHA-1 Git repositories, and this one uses the SHA-256 object format ([ADR 0007](0007-documentation.md)): `tools/bc-check/check.sh` commits the files of the last tag, then the current files, into a temporary SHA-1 repository and runs the check there. Like in Ostrel, the tool is installed apart in `tools/bc-check`, as it does not support PHP 8.6 yet.

## Consequences

- The cache format can change in any version: a new version is read with an empty cache, the key of each closure holding the version of the format ([ADR 0004](0004-query-cache.md)).

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0021-public-api-and-compatibility.md
