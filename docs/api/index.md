---
title: API reference
description: Every public class of Eyrie, with its methods, parameters, return values and exceptions.
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

The public API of Eyrie is what these pages describe: the compatibility promise of [ADR 0014][adr] covers it. The other classes are marked `@internal`, and may change in any version. The guides explain how to use these classes together.

| Page | Classes |
|---|---|
| [Database](database.md) | `Database` |
| [Query](query.md) | `Query` |
| [Groups](groups.md) | `Groups` |
| [Page](page.md) | `Page`, `Results` |
| [FindsEntities](finds-entities.md) | `FindsEntities` |
| [Tracker](tracker.md) | `Tracker` |
| [Filters and logging](extension.md) | `Filter`, `QueryLogger` |
| [Migrations](migrations.md) | `Migrations` |
| [Mapping attributes](mapping.md) | `Entity`, `Column`, `PrimaryKey`, `Generated`, `NotMapped`, `Version`, `SoftDelete`, `Tenant`, `ForeignKey`, `ReferencedBy`, `LinkedBy`, `Index`, `Unique`, `Check`, `ValueObject`, `Trigger`, `SqlFunction` |
| [Documents](documents.md) | `DocumentStore`, `DocumentQuery`, `DocumentElements`, `DocumentGroups`, `DocumentTracker`, `Indexes`, `Document`, `ListOf`, `StoredAs` |
| [Exceptions](exceptions.md) | `EyrieException`, `LogicException`, `InvalidArgumentException`, `RuntimeException`, `UntranslatableExpression`, `MappingException`, `StaleEntityException`, `LockNotAvailableException`, `TransactionCancelledException`, `WriteConflictException`, `InvalidCursorException`, `MigrationException` |
| [Bridges](bridges.md) | `ConnectionFactory`, `LazyLoadRecorder`, `QueryPaginator`, `QueryFilter`, `GenerateMigrationCommand`, `RunMigrationsCommand`, `MigrationStatusCommand`, `CheckSchemaCommand`, `CheckIndexesCommand`, `CreateIndexesCommand`, `MapEntity`, `UniqueEntity`, `Symfony: EntityUserProvider`, `Laravel: EntityUserProvider`, `Laravel: Unique`, `Exists` |

[adr]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
