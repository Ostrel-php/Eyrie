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

## Phase 7: Trial in a Symfony application

- [x] The same shop written with Eyrie and with Doctrine, on 5.5 million rows, with identical answers ([bench/shop](https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop))
- [x] Benchmark of both applications on php-fpm and FrankenPHP, one server at a time ([results](benchmark.md))
- [x] Fixes found by the trial: typed sums in `groupBy()`, link tables and foreign keys read without a useless join
- [x] Release 0.2.2

## Version 0.3.0: functions, dates and groups

See [ADR 0016](adr/0016-functions-dates-and-groups.md):

- [x] Persistent connections, for php-fpm ([ADR 0005](adr/0005-runtimes.md))
- [x] The missing functions of [DQL][dql], with their PHP equivalent (table below), and `trim()` as in PHP
- [x] Group by month or by day, in the time zone of PHP
- [x] Order and filter groups by their result, such as the ten best sellers

| DQL | Eyrie |
|---|---|
| `ABS`, `CONCAT`, `LENGTH`, `LOWER`, `UPPER`, `MOD`, `SIZE`, `IDENTITY` | Done: `abs()`, `.`, `mb_strlen()`, `strtolower()`, `strtoupper()`, `%`, `count()`, `$o->customer->id` |
| `BETWEEN`, `IN`, `LIKE`, `IS NULL`, `EXISTS` on a relation | Done: `>= && <=`, `in_array()`, `str_contains()` and others, `=== null`, `array_any()` |
| `COUNT`, `SUM`, `MIN`, `MAX`, `AVG` | Done; the average of a group is `array_sum(...) / count(...)` |
| `CURRENT_DATE`, `CURRENT_TIME`, `CURRENT_TIMESTAMP` | Done: `new \DateTimeImmutable()`, computed by PHP |
| `TRIM` | Done: `trim()`, `ltrim()`, `rtrim()`, with or without a list of characters |
| `SUBSTRING`, `LOCATE`, `SQRT` | Done: `mb_substr()`, `mb_strpos()`, `sqrt()` |
| `DATE_ADD`, `DATE_SUB`, `DATE_DIFF` | Done: `->modify()`, `->diff()->days` |
| Functions added by the application | Done: `#[SqlFunction]` on a PHP function |
| Subqueries on another entity, `ALL`, `ANY` | Later |

## Version 0.4.0: functions, procedures and triggers of the database

See [ADR 0017](adr/0017-database-functions-and-triggers.md):

- [x] Functions and procedures in `.sql` files, followed by the migrations, with their changes detected
- [x] Triggers declared on the entities
- [x] Values computed by the database read back into the entities
- [x] Functions of the database in closures, procedures, and functions returning rows

## Version 0.4.1: fixes

- [x] Refuse a value that the database cannot store: an `array` written to a text column is saved as the word `Array`, with a warning only
- [x] Name the property whose type cannot be read (`array`, `DateTime`, value objects), instead of a `TypeError`
- [x] Property hooks: the ones of a property do not run on the values of the database, and a virtual property is not a column
- [x] Closures in a value computed in PHP: `in_array($u->id, array_map(fn(User $x) => $x->id, $users))`
- [x] Partial, expression and `gin` indexes, with the options of `#[Index]` and `#[Unique]`
- [x] Two closures of the same chain on one line, such as `->where(...)->where(...)`, and a closure given to `array_map()` next to the one of a query
- [x] Generate the migration of a function whose return type changes, with its `DROP FUNCTION`, instead of reporting the error of PostgreSQL

## Version 0.5.0: types and references

See [ADR 0018](adr/0018-property-types-and-references.md):

- [x] JSON columns: an `array` property stored as `jsonb`
- [x] Value objects as properties, such as `Uuid` or `Money`, with a converter
- [x] Refer to an entity by its primary key without loading it, to write a relation
- [x] Compare a relation with an entity: `$o->customer === $customer`, `in_array($o->customer, $customers, true)`
- [x] `array_any()` and `array_all()` on a list of values, for a number of conditions known at run time: `array_any($words, fn($w) => str_contains($p->name, $w))`

## Version 0.6.0: queries

See [ADR 0019](adr/0019-streaming-locks-and-subqueries.md):

- [x] Read the results of a query one by one, for exports that do not fit in memory
- [x] Lock the rows read in a transaction: `FOR UPDATE`, `SKIP LOCKED`
- [x] `DISTINCT`
- [x] Conditions on the entities of a collection loaded by `include()`
- [x] Subqueries on an entity without a relation: `ALL`, `ANY`, `IN (SELECT ...)`
- [x] Ostrel: cursor pagination, nested filter objects

## Version 0.7.0: schema

- [x] Propose to remove an index, a unique constraint or a default value that the entity no longer declares
- [x] Composite primary keys

## Version 0.8.0: code tools

See [ADR 0020](adr/0020-code-tools.md):

- [x] PHPStan extension reporting the closures that cannot be translated
- [x] The same formatting rule for PHP-CS-Fixer and Rector: one call per line when closures share one

## Version 0.9.0: properties of several columns

See [ADR 0021](adr/0021-properties-of-several-columns.md):

- [x] Value objects of several columns, such as an amount and its currency or an address
- [x] Relations to an entity with a composite primary key
- [x] `insert()` sorts the entities by their relations, and `delete()` in the other direction

## Version 0.10.0: Doctrine and SQLite

See [ADR 0023](adr/0023-rector-conversions.md):

- [x] Rector rule converting the entities of Doctrine, on the same tables
- [x] Rector rule fixing the closures that have a translatable equivalent, such as a getter or `substr()`
- [x] `#[NotMapped]`, for a property without a column

See [ADR 0022](adr/0022-sqlite.md):

- [x] Queries and writes on SQLite, with the meaning they have on PostgreSQL
- [x] `createTables()`, for tests without migrations, on both databases
- [x] Generated migrations, also from the tables of Doctrine
- [x] The integration tests on both databases in CI

## Version 0.11.0: MySQL and MariaDB

See [ADR 0024](adr/0024-mysql.md):

- [x] Queries and writes on MySQL 8.4 and 9.7, and on MariaDB 10.11 to 12.3, with the meaning they have on PostgreSQL
- [x] Generated migrations, which continue where they failed
- [x] Triggers, functions and procedures
- [x] The integration tests on the four databases in CI

## Version 0.12.0: upsert, filters and locks

- [x] Pages by cursor without Ostrel: `Query::page()` ([ADR 0019](adr/0019-streaming-locks-and-subqueries.md))

See [ADR 0026](adr/0026-upsert.md):

- [x] `upsert()`, by the primary key or a `#[Unique]`, on the four databases
- [x] `insertMissing()`, which leaves the existing rows unchanged

See [ADR 0027](adr/0027-query-filters.md):

- [x] `filtered()` and `unfiltered()`: a `Database` whose queries add the conditions of filters, such as a tenant
- [x] The connection state shared by a `Database` and its filtered copies
- [x] Guides: conditions written once, filters in Symfony and Laravel, row-level security of PostgreSQL
- [x] A query that reads a filtered entity through a join or a subquery throws

See [ADR 0028](adr/0028-native-filters.md):

- [x] `#[SoftDelete]`: deleted rows hidden from queries, collections and subqueries; `withDeleted()`, `onlyDeleted()`, `softDelete()` and `restore()`
- [x] `#[Tenant]`: `forTenant()` and `allTenants()`, queries and joins filtered, writes checked

See [ADR 0029](adr/0029-shared-locks-and-nowait.md):

- [x] `forShare()`, and `noWait: true` with `LockNotAvailableException`, on the four databases

Before freezing the API in 1.0.0 ([ADR 0014](adr/0014-public-api-and-compatibility.md)):

- [x] The backward compatibility check reads the rules of Rector and PHPStan, which it skipped
- [x] `Database::$compiler` is internal, like `LambdaCompiler`: the document mapper of 1.3.0 can change them without breaking the API ([ADR 0025](adr/0025-document-mapper.md))

## Version 0.12.1: fixes

- [x] The condition of the tenant on the joins of `orderByPath()`, `wherePath()`, filters and filtered `include()`, and the refusal of a filtered entity reached by a path
- [x] `link()` and `unlink()` checked against the tenant, and a tenant given as a value object or an enum
- [x] `update()` of an unchanged entity with a `#[Tenant]` on MySQL and MariaDB without `ATTR_FOUND_ROWS`
- [x] `upsert()` refused on an entity with a `#[SoftDelete]`, and always run in a transaction

## Version 1.0.0

- [x] Review of the public API: what stays public, what becomes `@internal` ([ADR 0014](adr/0014-public-api-and-compatibility.md))
- [x] Review of the guides and of the documentation: rewritten, with the API reference generated from the docblocks ([ADR 0007](adr/0007-documentation.md))
- [x] Trial in a real application: the same Symfony shop written with Eyrie and with Doctrine ([bench/shop](https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop)), with identical answers on 5.5 million rows, and the published version tried in a new Symfony application before each release
- [x] `SECURITY.md`, `CONTRIBUTING.md` and `UPGRADE-1.0.md`
- [x] Flex recipe for 1.0: the comments name the four databases, and the URL is resolved (published in `Ostrel-php/eyrie-recipes` with the tag)
- [x] Code coverage measured on the four databases, and the benchmarks run on GitHub Actions
- [x] The backward compatibility check blocks the CI, against `v1.0.0` ([ADR 0014](adr/0014-public-api-and-compatibility.md))
- [x] Release 1.0.0: tag, GitHub release, Packagist and the Flex recipe

## Known limits

- A relation in a value object, and a many-to-many relation to an entity with a composite primary key ([ADR 0021](adr/0021-properties-of-several-columns.md))
- PostgreSQL arrays: `JSONB` holds the same lists ([ADR 0018](adr/0018-property-types-and-references.md))
- Two separate queries on the same line, when their closures have the same operator, parameters and variables: PHP only tells the line of a closure. PHPStan reports them, PHP-CS-Fixer and Rector separate them ([ADR 0020](adr/0020-code-tools.md))
- Computations with `null` give `null`, as in SQL, where PHP reads it as `0` or an empty string ([ADR 0006](adr/0006-null-semantics.md))

## Version 1.1.0

See [ADR 0030](adr/0030-filters-in-joins-and-subqueries.md):

- [x] The filters of `filtered()` in the joins and subqueries that read a filtered entity, instead of an exception
- [x] The tenant in the joins inside subqueries

See [ADR 0031](adr/0031-ordered-and-indexed-collections.md):

- [x] Ordered collections: `orderBy:` on `#[ReferencedBy]` and `#[LinkedBy]`
- [x] Indexed collections: `indexBy:`
- [x] The Rector rule converts `#[ORM\OrderBy]` and `indexBy` of Doctrine

See [ADR 0032](adr/0032-framework-integrations.md):

- [x] Symfony: entities in controller arguments, `#[UniqueEntity]` and the user provider
- [x] Laravel: the user provider, and the rules `Unique` and `Exists`

See [ADR 0033](adr/0033-entities-from-raw-sql.md), [ADR 0034](adr/0034-upsert-and-soft-delete.md) and [ADR 0035](adr/0035-checks-and-comments.md):

- [x] Entities from raw SQL: `fromSql()`
- [x] `upsert()` restores a soft deleted row
- [x] Check constraints and comments in the generated migrations
- [x] Translations of the changed guides
- [x] Release 1.1.0: tag, GitHub release, Packagist and the Flex recipe

## Version 1.2.0: porting from Doctrine

- [x] `groupBy()` on several values ([ADR 0037](adr/0037-groups-of-several-values.md))

The porting, see [ADR 0036](adr/0036-porting-from-doctrine.md):

- [x] The queries: `createQueryBuilder()` and `createQuery()` converted to closures
- [x] The repositories, with a trait for `find()`, `findBy()` and `findOneBy()`, and the injected entity managers
- [x] The analysis of the project, and the conversion of `flush()`
- [x] `include()` for the relations read in PHP and in Twig, completed by a recording of the lazy loads
- [x] The collections, converted to arrays
- [x] The report, the command and the guide
- [x] Release 1.2.0: tag, GitHub release, Packagist and the Flex recipe

## Version 1.3.0: document mapper

A document mapper (ODM) for MongoDB, experimental, see [ADR 0025](adr/0025-document-mapper.md):

- [x] The compiler of the closures, independent of SQL
- [x] Mapping, connection and conditions
- [x] Writes, transactions, and lists changed on the server
- [x] References with `include()`
- [x] Projections, groups and the elements of the lists
- [x] Tenants, soft delete, filters and `fromPipeline()`
- [x] Indexes, cache warm-up and PHPStan rule
- [x] Symfony and Laravel
- [x] Guide, translations and benchmark
- [ ] Release 1.3.0: tag, GitHub release, Packagist and the Flex recipe

[dql]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/dql-doctrine-query-language.html#functions-operators-aggregates
