# Changelog

The format is based on [Keep a Changelog][keep-a-changelog], and Eyrie follows [Semantic Versioning][semver]. Since 1.0, a minor or patch version does not break the public API; before 1.0, a minor version could ([ADR 0014][adr-0014]).

## [Unreleased]

## [1.3.0] - 2026-12-27

### Added

- **Experimental:** `DocumentStore`, a document mapper for MongoDB 8.0 and later, in `Eyrie\Document`: the classes are described with `#[Document]`, `#[ListOf]` and `#[StoredAs]`, and queried with the same closures as the entities (ADR 0025). See [Documents of MongoDB](https://github.com/Ostrel-php/Eyrie/blob/main/docs/guides/documents.md).
- `eyrie:indexes:check` and `eyrie:indexes:create` compare the indexes of the documents with the ones of MongoDB, and create the missing ones, in Symfony, in Laravel and with `vendor/bin/eyrie`. `eyrie.php` can return an `Indexes`, or an array of `Migrations` and `Indexes` (ADR 0025).
- The PHPStan rule, `eyrie:lint`, `eyrie:warm` and the cache warm-up of Symfony include the queries on the documents (ADR 0025).
- **Symfony:** the options `documents`, the URL of MongoDB, and `request_documents`. The provider `eyrie` of `security.yaml`, `#[MapEntity]`, `#[UniqueEntity]` and the profiler work with the documents (ADR 0025).
- **Laravel:** the option `documents`, read from `EYRIE_DOCUMENTS_URL`. The driver `eyrie` of `config/auth.php` and the rules `Unique` and `Exists` work with the documents (ADR 0025).

### Changed

- `eyrie:lint` and `eyrie:warm` print "translated" where they printed "translated to SQL".

## [1.2.0] - 2026-12-27

### Added

- `vendor/bin/eyrie-port` converts an application from Doctrine ORM 3: the entities, the query builders and the DQL, the repositories, the injected entity managers, `flush()`, the collections, and `include()` for the relations read in PHP and in Twig. The original code stays in a comment, and `eyrie-port report` lists what is left to do: see [Coming from Doctrine](https://github.com/Ostrel-php/Eyrie/blob/main/docs/guides/doctrine.md) (ADR 0036).
- `LazyLoadRecorder`: a middleware of DBAL that records the lazy loads of Doctrine while the tests run, for `eyrie-port` (ADR 0036).
- `groupBy()` on several values: the key closure returns an array, such as `['status' => $o->status, 'country' => $o->country]`, and the result closure reads `$key['status']` (ADR 0037).
- `FindsEntities`: a trait that gives `find()`, `findAll()`, `findBy()`, `findOneBy()` and `count()` to a repository, as the ones of Doctrine (ADR 0036).
- **Symfony:** `include:` on `#[MapEntity]`, to load relations with the entity of the route: `#[MapEntity(include: ['author', 'comments.author'])]`.
- `Results`: a page of results by number, with the total given by `count()`.

### Fixed

- **Rector:** the converted entities keep the empty lines between their members.

## [1.1.0] - 2026-12-26

### Added

- The filters of `filtered()` reach the entities read through a relation or a subquery, which threw a `LogicException`: their condition is added to the subqueries of a collection or of another entity, to the `ON` clause of the join of a nullable relation, whose entity then reads as `null`, and to the `WHERE` clause for a relation that cannot be null, whose hidden entity leaves out the row that reads it (ADR 0030). `update()` keeps the foreign key of a hidden relation, but a `clone` or an unserialized copy of the entity needs `track()`: see [the guide](https://github.com/Ostrel-php/Eyrie/blob/main/docs/guides/queries.md#updating-a-copy-of-an-entity-with-a-hidden-relation).
- The joins inside a subquery have the condition of the tenant of their entity, as the other joins do (ADR 0028).
- `orderBy:` and `indexBy:` on `#[ReferencedBy]` and `#[LinkedBy]`: a collection loaded by `include()` follows the order of properties of its entity, and can have the values of one of them as keys, such as the translations of a product by locale (ADR 0031).
- **Rector:** the rule converting the entities of Doctrine converts `#[ORM\OrderBy]` and `indexBy` into these arguments.
- **Symfony:** a controller argument typed with an entity receives the one of the route, by its primary key or with `{slug:post}`, and `#[MapEntity]` to choose how. A resolver of the application for its entities still comes first when the route only has an `id`; `#[UniqueEntity]` checks a value during the validation; the provider `eyrie` of `security.yaml` loads the users. The option `request_database` gives the first two the database of the request, such as the one of a tenant (ADR 0032).
- **Laravel:** the driver `eyrie` of `config/auth.php` loads the users from an entity, and the rules `Unique` and `Exists` read a property of an entity (ADR 0032).
- `Database::fromSql()`: a query on the entities that a `SELECT` returns, such as a recursive query, a `UNION` or a window function. Every operator applies, and so do the tenant, the soft delete and the filters (ADR 0033).
- `upsert()` of an entity with a `#[SoftDelete]`, which it refused: the deleted row that has the key is restored. `insertMissing()` accepts one whose `#[Unique]` leaves the deleted rows out (ADR 0034).
- `#[Check]`: the check constraints in the generated migrations, on the four databases (ADR 0035).
- `comment:` on `#[Column]`, `#[ForeignKey]` and `#[Entity]`: the comments of the columns and the tables in the generated migrations, except on SQLite. The Rector rule converts the ones of Doctrine (ADR 0035).

### Changed

- A query that reads an entity with a `#[Tenant]` through a join inside a subquery needs `forTenant()` or `allTenants()`: it read the rows of every tenant (ADR 0030).
- A query inside a closure, started from a copy of the database with a filter or a tenant that the query around it does not have, throws a `LogicException`: they were ignored (ADR 0030).
- The aggregates, such as `count()`, leave out an order that does not choose the rows: PostgreSQL sorted them for nothing.

### Fixed

- A reference, such as the tenant that `insert()` gives to an entity, can be serialized: storing a new user in the session threw a `LogicException`.
- `update()` leaves the foreign key of a relation that `include()` read as `null` because its row belongs to another tenant: it was erased.
- **MySQL and MariaDB:** a computed column whose expression changes keeps its indexes, which needed another migration, and the values of an `ENUM` given by `#[Column(type: ...)]` are written as they are, instead of in capitals.
- **MySQL and MariaDB:** a migration that changes a column keeps it `INVISIBLE`, `VIRTUAL`, and with the check that MariaDB has in its definition: they were lost.
- **MySQL:** `in_array()` with a list that holds a value twice could return its rows twice.
- **Documentation:** `orderBy()` sorts the `null` values last in ascending order, on every database, as on PostgreSQL: the guide and the reference said the opposite.

## [1.0.0] - 2026-12-25

The public API is frozen: see [UPGRADE-1.0.md](https://github.com/Ostrel-php/Eyrie/blob/main/UPGRADE-1.0.md) to come from 0.12.

### Added

- Raw SQL converts its parameters: `fetchAll()`, `iterate()` and `execute()` accept enums, value objects and dates, which they refused. A date is sent as an instant, in UTC on MySQL, MariaDB and SQLite: format it for a `DATE` column.
- `Eyrie\Exception\EyrieException`, implemented by every exception that Eyrie throws: `catch (EyrieException $e)` catches all of them, apart from the errors of PDO and of the database. The misuses throw `Eyrie\Exception\LogicException` or `InvalidArgumentException`, which extend the classes of PHP that they replace, and a deadlock that cancels a transaction on MySQL throws `TransactionCancelledException`, a `\PDOException` (ADR 0014).

### Changed

- **Symfony:** the default `url` is `%env(resolve:DATABASE_URL)%`, as for Doctrine: a parameter such as `%kernel.project_dir%` is replaced in it, for a SQLite file.
- `vendor/bin/eyrie --version` gives the version of Eyrie, and the command tells when the current directory has no `eyrie.php`.
- The configuration file that Laravel publishes has no license header any more: it is a file of the application.
- `new Database()` throws when its `driver` differs from the one of a connection given as is: it was ignored. With a closure, the driver is still `pgsql` by default.
- The constructors of `Query` and `Tracker`, and `UntranslatableExpression::at()`, are internal: Eyrie creates them.
- `insert()`, `update()`, `delete()`, `softDelete()` and `restore()` of several entities, and `Tracker::save()`, run in a transaction: all the entities are written or none. On PostgreSQL and MySQL, several statements could leave a part of them written. After a failure, the properties that the rolled back writes had changed, such as a version, are put back (ADR 0010).

### Fixed

- `wherePath()` with an unknown operator throws an `InvalidArgumentException` instead of an `\UnhandledMatchError`.
- **Laravel:** with the routes in cache (`php artisan optimize`), a route that runs a query no longer fails with a `ParseError`: the name that laravel/serializable-closure gives its closures, which holds their code, broke the translated file.
- **Symfony:** the panel of Eyrie is shown in the profiler and its toolbar again: its collector had no name.
- A closure of `eval()`, such as one of tinker, no longer raises a warning of `filemtime()` before its `UntranslatableExpression`.

## [0.12.2] - 2026-12-24

### Changed

- The same code as 0.12.1, published again from a history without the working notes of the project. 0.12.0 and 0.12.1 are withdrawn, as their tags pointed to the removed commits: see their changes below.

## 0.12.1 - 2026-12-24 [YANKED]

### Fixed

- **Tenants:** the joins of `orderByPath()`, `wherePath()`, filters and filtered `include()` have the condition of the tenant, and `orderByPath()` or `wherePath()` through a filtered entity throws, as a closure does. `link()` and `unlink()` refuse an entity or a target of another tenant. `forTenant()` accepts a value object or an enum, such as a `Uuid`.
- **MySQL and MariaDB:** `update()` of an unchanged entity with a `#[Tenant]` no longer throws a `StaleEntityException` on a connection opened without `ATTR_FOUND_ROWS`.
- **Upsert:** `upsert()` and `insertMissing()` refuse an entity with a `#[SoftDelete]`, whose deleted row would match the key. A call with one entity runs in a transaction too, so that nothing is written when reading its key fails (ADR 0026, ADR 0028).

### Changed

- The translated closures are compiled again after the update: clear and warm up the cache on deployment, as usual.

## 0.12.0 - 2026-12-24 [YANKED]

### Added

- **Insert or update:** `$db->upsert(fn(Product $p) => $p->sku, ...$products)` inserts the entities whose key is not in the table and updates the others, by the primary key or a `#[Unique]`, then gives each entity the primary key of its row. `insertMissing()` leaves the existing rows unchanged (ADR 0026).
- **Filters:** `$db->filtered(new TenantFilter($tenant))` returns a copy of the database whose queries also match the conditions of the filter, for each entity it names. The copy shares the connection and its transaction; `unfiltered()` removes a filter. A query that reads a filtered entity through a join or a subquery throws, rather than ignore the filter (ADR 0027).
- **Soft delete and tenants:** `#[SoftDelete]` hides the deleted rows from the queries, collections and subqueries of an entity, with `softDelete()`, `restore()`, `withDeleted()` and `onlyDeleted()`. `#[Tenant]` limits the queries, joins and writes of an entity to the tenant of `$db->forTenant($tenant)`, and throws without it, unless `allTenants()` is used. The migrations index the tenant, then the date of deletion (ADR 0028).
- **Shared locks and NOWAIT:** `forShare()` locks the rows read in a transaction while letting other transactions read and share-lock them. `noWait: true`, on `forUpdate()` and `forShare()`, throws a `LockNotAvailableException` instead of waiting for a row that another transaction locked (ADR 0029).
- **Pages by cursor without Ostrel:** `$query->page(20, $cursor)` returns a `Page` with the items and the cursors of the next and previous pages. A malformed cursor, or one built for another order, throws an `InvalidCursorException`. The `QueryPaginator` of Ostrel uses it, with the same cursors as before (ADR 0019).

### Changed

- `Database::$compiler` is internal, like its class: only its `stats` may be read.

## [0.11.0] - 2026-12-16

### Added

- **MySQL 8.4 or later:** the same entities and closures, with the same meaning, such as texts compared exactly. `new Database(..., driver: 'mysql')`, a `mysql://` URL in Symfony, a `mysql` connection in Laravel (ADR 0024).
- **MariaDB 10.11 or later:** in the same way, with the driver `mariadb`, also recognized by the `serverVersion` of a URL.
- **Migrations for MySQL and MariaDB:** generated, checked, and run statement by statement. One that fails keeps what it did, and continues from the statement that failed once its file is fixed.
- **Triggers, functions and procedures of MySQL and MariaDB:** kept in `.sql` files and followed by the migrations, as on PostgreSQL. `call()` returns their `OUT` and `INOUT` parameters.

### Changed

- The translated closures are compiled again after the update: clear and warm up the cache on deployment, as usual.

## [0.10.0] - 2026-12-16

### Added

- **Rector rule converting the entities of Doctrine:** `DoctrineEntityRector` replaces the attributes of Doctrine by the ones of Eyrie, on the same tables. What has no equivalent keeps its Doctrine attribute (ADR 0023).
- **Rector rule fixing the closures:** `TranslatableClosureRector` replaces a getter by its property, `substr()` by `mb_substr()`, `isset()` and `is_null()` by a comparison with `null` (ADR 0023).
- **`#[NotMapped]`:** a property without a column, neither read nor written.
- **SQLite 3.40 or later:** the same entities and closures, with the same meaning, for a small application or for tests without a server. `new Database(..., driver: 'sqlite')`, a `sqlite://` URL in Symfony, a `sqlite` connection in Laravel. Migrations are generated for it too, also from the tables of Doctrine (ADR 0022).
- **`Database::createTables()`:** creates the tables of the entities without migrations, on both databases.

### Changed

- `ext-pdo_pgsql` is suggested instead of required, as `ext-pdo_sqlite`.
- A `Database` given a connection to another database than PostgreSQL or SQLite throws at once, instead of failing on its first query.
- The translated closures are compiled again after the update: clear and warm up the cache on deployment, as usual.

### Fixed

- **Data loss:** `update()` set to `NULL` the foreign key of a relation with a default value, such as `public ?Country $country = null;`, when the entity was read without `include()`. Such a relation is now left uninitialized, as the other ones: `update()` does not write it, and reading it throws an `Error`. A default value in the constructor was not affected.
- **Precision loss:** a `float` was sent with 14 digits, so that `0.1 + 0.2` was saved as `0.3`. It now keeps its digits, when it is written and when it is compared.
- The default value of a text column created by another tool as a `VARCHAR` was reported as different by `eyrie:schema:check`, and set again by each generated migration.
- A migration whose file name has only digits, such as `20261216.sql`, failed with a `TypeError`.

## [0.9.0] - 2026-12-16

### Added

- **Value objects of several columns:** `#[ValueObject]` without argument stores each property in its own column, such as an amount and its currency, or an address. Queries read its properties, and compare, select and update the whole object (ADR 0021).
- **Relations to an entity with a composite primary key:** `public OrderLine $line` has a column for each one of the key. `#[ForeignKey(['order' => 'order_id', 'product' => 'product_id'])]` names them, and two relations can share one, such as a `tenant_id`.
- **`insert()` sorts the entities:** each one is inserted after the ones it refers to, whatever the order of the arguments, with one statement for each class. `delete()` does the opposite.

### Changed

- **Breaking:** `#[ValueObject]` without argument stored a class with `fromString()` and `__toString()` in one column. Such a class needs no attribute: remove it.
- The primary keys given by `insert()` follow its new order. An entity given twice is written once.

### Fixed

- An aggregate of a value that does not depend on the entity, `sum(fn(Order $o) => $x)`, produced invalid SQL: it is refused.

## [0.8.0] - 2026-12-16

### Added

- **PHPStan extension:** reports the query closures that cannot be translated to SQL, with the engine that runs them. It is loaded by `phpstan/extension-installer`, or with `vendor/ostrel-php/eyrie/extension.neon` (ADR 0020).
- **PHP-CS-Fixer and Rector rules:** `OneQueryClosurePerLineFixer` and `OneQueryClosurePerLineRector` write a query with one call per line when the closures of two calls share a line.

### Fixed

- `eyrie:lint` and `eyrie:warm` gave no file and line for some errors, such as a collection used as a value. A wrong argument in the attribute of an entity stopped them, instead of being listed.

## [0.7.0] - 2026-12-16

### Added

- **Composite primary keys:** `#[PrimaryKey]` on several properties, also typed with an entity, for a link table with more columns (ADR 0009). `reference()` takes their values by property.
- **Migrations:** an index, a unique constraint or a default value that a generated migration created, and that no attribute declares any more, is proposed for removal as a comment (ADR 0015).

### Changed

- A default value that differs from the one of `#[Column]` is changed by the next migration, and reported by `eyrie:schema:check`. It was ignored.
- Another primary key is written in the migration as a comment. It was ignored.

## [0.6.0] - 2026-12-16

### Added

- **Reading by batches:** `foreach ($query as $user)` reads the results with a cursor of PostgreSQL, for an export that does not fit in memory (ADR 0019).
- **Locks:** `forUpdate()`, and `forUpdate(skipLocked: true)` for a queue shared by several workers.
- **`distinct()`**, also counted by `count()`.
- **Filtered collections:** `include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))`.
- **Queries on another entity** in a closure, without a relation: `$db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email)`, and `count()`, `sum()`, `average()`, `min()` and `max()`.
- **Ostrel:** `paginateByCursor()` of the `QueryPaginator`, and nested filter objects.

### Changed

- `in_array($u->id, $query->toList())` runs a single statement, with a subquery, when both queries read the same database.

## [0.5.0] - 2026-12-16

### Added

- **JSON:** an `array` property is stored in a `JSONB` column (ADR 0018).
- **Value objects:** a class with `fromString()` and `__toString()`, such as the `Uuid` and `Ulid` of Symfony, is stored without configuration, also as a primary key. `#[ValueObject]` gives the conversion of the others.
- `\DateTime` and the classes extending `\DateTime` or `\DateTimeImmutable`, such as `CarbonImmutable`.
- **References:** `$db->reference(Customer::class, 5)` gives an entity of which only the primary key is known, without a query, to write or compare a relation, or to delete.
- A relation is compared with an entity: `$o->customer === $customer`, `in_array($o->customer, $customers, true)`.
- **Conditions on a list:** `array_any($words, fn(string $w) => str_contains($p->name, $w))`, for a number of conditions known at run time.

### Changed

- **Breaking:** a property whose type cannot be stored is refused when its entity is first used, instead of failing when it is read.

## [0.4.1] - 2026-12-16

### Added

- **Indexes:** `#[Index]` and `#[Unique]` take the options `where`, `using` and `expression`, for partial, `gin` and expression indexes: `#[Index(expression: 'lower(email)')]`.

### Fixed

- An `array` sent to the database was saved as the word `Array`, with a warning only: it is refused.
- The hooks of a property ran again on the values read from the database, and the result of its `get` hook was written. The table now holds the raw value. A virtual property was mapped to a column.
- The closures of one chain on the same line, `->where(...)->where(...)`, or next to the one of `array_map()`, were refused.
- A closure in a value computed in PHP, as in `in_array($u->id, array_map(fn(User $x) => $x->id, $users))`, produced invalid code.
- The return type of an SQL function can change: the migration drops it first, instead of failing.
- A column that its property cannot hold is reported with the name of the property, instead of a `TypeError`.

## [0.4.0] - 2026-12-15

### Added

- **Triggers** declared on an entity with `#[Trigger]`, and **functions and procedures** in `.sql` files: the migrations create them and follow their changes, body included, and `eyrie:schema:check` compares them in CI. The `functions` and `ignored_functions` options are new (ADR 0017).
- **Values computed by the database:** a property with `#[Generated]` is never written, and read back after each write. With an expression, `#[Generated('unit_price * quantity')]`, the migrations create a computed column.
- **Functions of the database in closures**, with `#[SqlFunction]` on a PHP function or static method, for operators too.
- **Procedures** with `$db->call('close_month', 2026, 3)`, and functions returning rows with `$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])`.

## [0.3.0] - 2026-12-15

### Added

- **Groups:** after `groupBy()`, `where()`, `orderBy()`, `orderByDescending()`, `take()`, `skip()` and `count()` apply to the results of the groups: `->orderByDescending(fn(Sales $s) => $s->quantity)->take(10)` (ADR 0016).
- **Dates:** `modify()`, `diff()->days`, `format()` and `setTimezone()` on a date, with the results of PHP in its time zone, to group by month for example (ADR 0016).
- **Functions:** `mb_substr()`, `mb_strpos()`, `sqrt()`, `ltrim()`, `rtrim()`, and the characters of `trim()`.
- **Persistent connections** for php-fpm, with the `persistent` option of the Symfony bundle and of the Laravel service provider: a request no longer opens its connection (ADR 0005).

### Changed

- **Breaking:** `groupBy()` returns a `Groups` object. A `where()` after it receives the result of each group instead of a row: move the ones that filter the rows before `groupBy()`. `orderBy()`, `take()` and `skip()` are refused before it.
- **Breaking:** the dates of the entities are in the default time zone of PHP, instead of the one of the database session. They are the same instants.
- In a condition, what does not depend on the entity is decided in PHP: `$search === null || ...` no longer sends a parameter, and the SQL only holds the condition that applies.

### Fixed

- `trim()` only removed the spaces: it removes tabs and line breaks too, as in PHP.
- An optional filter such as `$search === null || str_contains($u->email, $search)` failed when the variable was `null`.

## [0.2.2] - 2026-12-15

### Changed

- `count($product->categories)`, and a closure on a many-to-many collection that only reads the primary key, read the link table alone: 18 times faster on 100,000 products.
- The primary key of a related entity, such as `$order->customer->id`, is read from the foreign key, without a join.

### Fixed

- In `groupBy()`, the sum of an `int` was a string when its column is a `BIGINT`, the type that the migrations give it: a typed result object could not be created. Computed values, and `min()` and `max()` of a property, now have their PHP type too.
- In `groupBy()`, the sum of values that are all `null` is `0`, as `array_sum()`, instead of `null`.

## [0.2.1] - 2026-12-15

### Added

- **Symfony Flex recipe:** registers the bundle and creates its configuration, from the [Ostrel-php/eyrie-recipes](https://github.com/Ostrel-php/eyrie-recipes) repository (ADR 0013).

### Fixed

- In debug, every page of a Symfony application failed when the database was down or `DATABASE_URL` was not defined, even without a query: the connection is now opened by the first statement, instead of by the creation of `Database`.

## [0.2.0] - 2026-12-15

Migrations generated from the entities, the missing kinds of relations, and a fix of several conditions on `null` that returned wrong rows. The relation attributes have new names: see "Changed".

### Added

- `Database` accepts a closure creating the `PDO` connection: a worker whose connection is lost opens a new one (ADR 0005). The Symfony bundle and the Laravel service provider use it.
- `str_contains()`, `str_starts_with()` and `str_ends_with()` accept a text that depends on the entity: `str_contains($u->email, $u->firstName)`.
- **Migrations:** SQL migrations generated from the entities, run in order, and a check of the database for CI, with the commands `eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` and `eyrie:schema:check` in Symfony and Laravel, and `vendor/bin/eyrie` without a framework (ADR 0015). The tables of removed and renamed entities are detected, and `ignored_tables` and `ignored_columns` list what to leave alone. `#[Column]` takes a `type` and a `default`, `#[Index]` and `#[Unique]` are new.
- **Relations:** many-to-many relations with `#[LinkedBy]`, written with `link()` and `unlink()`, and the other side of one-to-one relations with `#[ReferencedBy]` (ADR 0009).
- `include()` goes through collections: `include(fn(User $u) => $u->orders, fn(Order $o) => $o->user)`.
- **Optimistic locking:** an entity with a `#[Version]` property throws a `StaleEntityException` instead of erasing a concurrent change (ADR 0010).

### Changed

- **Breaking:** `#[OneToMany(Order::class, mappedBy: 'user')]` is now `#[ReferencedBy(Order::class, 'user')]`, `#[ManyToOne(column: 'owner_id')]` is now `#[ForeignKey('owner_id')]`, and `#[Id]` is now `#[PrimaryKey]` (ADR 0009).
- `insert()` inserts consecutive entities of the same class with one statement: 22 times faster than Doctrine for 1,000 entities.
- `in_array()` sends its list as a single array parameter, `= ANY(?)` instead of `IN (?, ?, ...)`: the SQL is the same for every size.

### Fixed

- The negation of a condition on a nullable column left out the `NULL` rows: `!($u->nickname === 'ada')`, `!in_array($u->nickname, $names)` (ADR 0006).
- `!in_array()` matched no row when the list contained `null`, and `in_array()` did not match the `NULL` rows.
- Two nullable columns that are both `NULL` were not equal, and `!==` left out the rows where only the right column is `NULL`.
- A condition selected or assigned from a nullable column was `null` instead of `false`.
- A list of more than 65,535 values, in `in_array()` or in the parents of an included collection, failed.
- On PHP 8.4, a relation typed with `self` was not recognized.
- The cause of a failed transaction was hidden when its rollback failed too.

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

[Unreleased]: https://github.com/Ostrel-php/Eyrie/compare/v1.3.0...HEAD
[1.3.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v1.3.0
[1.2.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v1.2.0
[1.1.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v1.1.0
[1.0.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v1.0.0
[0.12.2]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.12.2
[0.11.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.11.0
[0.10.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.10.0
[0.9.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.9.0
[0.8.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.8.0
[0.7.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.7.0
[0.6.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.6.0
[0.5.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.5.0
[0.4.1]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.4.1
[0.4.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.4.0
[0.3.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.3.0
[0.2.2]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.2.2
[0.2.1]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.2.1
[0.2.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.2.0
[0.1.0]: https://github.com/Ostrel-php/Eyrie/releases/tag/v0.1.0
[keep-a-changelog]: https://keepachangelog.com/en/1.1.0/
[semver]: https://semver.org/spec/v2.0.0.html
[adr-0014]: docs/adr/0014-public-api-and-compatibility.md
