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
| Querying | `Database`, `Query`, `Groups` and `Tracker`: their public methods and arguments, apart from the constructors of `Query`, `Groups` and `Tracker`. `Page` and its constructor |
| Mapping | The attributes `Entity`, `Column`, `PrimaryKey`, `Version`, `ForeignKey`, `ReferencedBy`, `LinkedBy`, `Index`, `Unique`, `Check` (since 1.1.0), `Generated`, `Trigger`, `SqlFunction`, `ValueObject`, `NotMapped`, `SoftDelete` and `Tenant` |
| Schema | `Eyrie\Schema\Migrations`, the format and the names of the migrations, `vendor/bin/eyrie` and its `eyrie.php` file |
| Translation | What a closure may contain ([translation rules](../guides/translation.md)), and the exceptions `UntranslatableExpression`, `MappingException`, `StaleEntityException`, `MigrationException`, `InvalidCursorException`, `LockNotAvailableException`, `TransactionCancelledException`, `LogicException`, `InvalidArgumentException` and `RuntimeException` of `Eyrie\Exception`, with their interface `EyrieException` |
| Extension | The interfaces `QueryLogger` and `Filter` |
| Bridges | `EyrieBundle` and its configuration, `EyrieServiceProvider` and its configuration, the commands `eyrie:lint`, `eyrie:warm`, `eyrie:clear`, `eyrie:migrations:*` and `eyrie:schema:check`, `QueryPaginator`, `QueryFilter` and `ConnectionFactory`, the classes of the commands of migrations and schema check in `Eyrie\Bridge\Console` (`GenerateMigrationCommand`, `RunMigrationsCommand`, `MigrationStatusCommand`, `CheckSchemaCommand`); since 1.1.0, the entities of the frameworks: `MapEntity`, `UniqueEntity` and `EntityUserProvider` for Symfony, `EntityUserProvider`, `Unique` and `Exists` for Laravel ([ADR 0032](0032-framework-integrations.md)) |
| Code tools | `extension.neon` and the `eyrie.untranslatable` identifier, `OneQueryClosurePerLineFixer` and its name, the Rector rules `OneQueryClosurePerLineRector`, `DoctrineEntityRector` and `TranslatableClosureRector`, the PHPStan rule `QueryClosureRule` |

Everything else is marked `@internal`: the expression tree, the parser, the compiler and its cache format, the SQL translator, the hydrator, the persister and the classes behind the commands and the profiler. PHPStan reports their use in applications.

Not covered: the generated SQL, which may improve in any version, the content of the cache directory, the profiler panel, and error messages.

### Compatibility rules

Before 1.0, a minor version may break the public API: each break is listed in the changelog under "Changed" or "Removed", with the change to make. From 1.0, the rules of Ostrel apply: no break in minor and patch versions, a deprecation for one minor version before a removal in a major version, and an `UPGRADE-x.0.md` for each major version.

### Checks

From the first tag, the quality job of the CI runs `roave/backward-compatibility-check` against the last tag (`make bc`), warning before 1.0 and blocking from 1.0. The lowest dependencies job already checks the declared minimum versions.

roave only reads SHA-1 Git repositories, and this one uses the SHA-256 object format ([ADR 0007](0007-documentation.md)): `tools/bc-check/check.sh` commits the files of the last tag, then the current files, into a temporary SHA-1 repository and runs the check there. Like in Ostrel, the tool is installed apart in `tools/bc-check`, as it does not support PHP 8.6 yet.

### Review before 1.0.0

The public classes were reviewed on 24 December 2026, before the API is frozen:

- The constructors of `Query` and `Tracker` take internal classes, and `Database::from()` and `Database::track()` create them: they are `@internal`, as the one of `Groups`.
- The table above lists what was added since 0.1.0.
- `new Database()` refuses a `driver` that differs from the one of a connection given as is, instead of ignoring it. Without a driver, a closure still opens a PostgreSQL connection.
- Every exception that Eyrie throws implements `Eyrie\Exception\EyrieException`. The misuses, such as a query without its tenant, throw `Eyrie\Exception\LogicException` or `InvalidArgumentException`, which extend the classes of PHP that they replace: code that catches `\LogicException` still works. The errors of PDO and of the database stay `\PDOException`.
- `fetchAll()`, `iterate()`, `execute()` and `$pdo` stay public: they are the way to raw SQL, documented as such.
- The commands of migrations and schema check of `Eyrie\Bridge\Console` stay public: an application of the Symfony console can register them, as `vendor/bin/eyrie` does. The other classes behind the commands are internal.
- Kept as they are: the internal methods of `Database` and `Query`, marked `@internal` rather than moved, the public constructor of `Page` for the tests of applications, and `orderByDescending()` next to `orderBy()`.

## Consequences

- The cache format can change in any version: a new version is read with an empty cache, the key of each closure holding the version of the format ([ADR 0004](0004-query-cache.md)).

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0021-public-api-and-compatibility.md
