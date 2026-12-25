---
title: "Bridges"
description: "The classes of the integrations: connection URLs, Ostrel and the console commands."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

The bundle of Symfony and the provider of Laravel are configured, not called: see their guides. These classes can be used directly: the commands of migrations, for instance, in an application of the Symfony console.

## ConnectionFactory

```php
final class Eyrie\Bridge\ConnectionFactory
```

Creates the PDO connection of Eyrie, to PostgreSQL, MySQL, MariaDB or SQLite, from a URL, as DATABASE_URL in Symfony, or from the
parameters of a connection, as in the database configuration of Laravel.

### driver()

```php
public static function driver(string $url): string
```

The driver of a URL, to give to Database before the connection is opened. MariaDB has its own scheme, or the one of MySQL
with `serverVersion=11.8.10-MariaDB`, as for Doctrine.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$url` | `string` |  | the URL of the connection |

**Returns** `'pgsql'|'mysql'|'mariadb'|'sqlite'`

### fromUrl()

```php
public static function fromUrl(string $url, bool $persistent = false): \PDO
```

`postgresql://user:password@host:5432/database?...` or `mysql://user:password@host:3306/database?...`; the query string
is otherwise ignored.
`sqlite:///relative/path.db`, `sqlite:////absolute/path.db` or `sqlite:///:memory:`, as for Doctrine.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$url` | `string` |  | the URL of the connection; the user and the password are URL-encoded |
| `$persistent` | `bool` | `false` | keeps the connection of a php-fpm process for its next requests |

**Throws** `InvalidArgumentException`: when the URL cannot be read, or its scheme is not supported

**Throws** `\PDOException`: when the connection fails

### fromParameters()

```php
public static function fromParameters(array $parameters, bool $persistent = false): \PDO
```

Opens a connection from its parameters, as in the database configuration of Laravel. PDO throws on errors, and a
MySQL or MariaDB connection uses utf8mb4 and counts the rows that an UPDATE finds, as the other databases do.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$parameters` | `array{driver?: 'pgsql'\|'mysql'\|'mariadb'\|'sqlite', host?: string, port?: int\|string, database: string, username?: ?string, password?: ?string}` |  | `driver` is `pgsql` by default; `database` is the path of the file on SQLite |
| `$persistent` | `bool` | `false` | keeps the connection of a php-fpm process for its next requests |

**Throws** `\PDOException`: when the connection fails

## QueryPaginator

```php
final class Eyrie\Bridge\Ostrel\QueryPaginator
```

Paginates an Eyrie query for an Ostrel list route, as the Doctrine bridge of Ostrel does for a QueryBuilder.

### Constructor

```php
public function __construct(?\Symfony\Component\ObjectMapper\ObjectMapperInterface $objectMapper = null)
```

Declare it as a service of the application: the bundle does not register it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$objectMapper` | `ObjectMapperInterface\|null` | `null` | maps the items to the DTO given as `$map`, which needs it |

### paginate()

```php
public function paginate(\Eyrie\Query $query, \Ostrel\Pagination\Pagination $pagination, ?\Ostrel\Sorting\Sort $sort = null, ?string $map = null, array $sortFields = [], bool $count = true): \Ostrel\Pagination\Page
```

The sort of the client comes after the order of the query, and ends with the primary key: pages do not
overlap when sorted values are equal.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$query` | `Query<E, R>` |  | the query of the list, with its own conditions and order |
| `$pagination` | `Pagination` |  | the page number and size requested by the client |
| `$sort` | `Sort\|null` | `null` | the sort requested by the client |
| `$map` | `class-string<T>\|null` | `null` | output DTO of the items, mapped with the ObjectMapper; the results of the query when null |
| `$sortFields` | `array<string, string>` | `[]` | paths of sorted fields that are not properties of the entity, such as ['author' => 'author.name'] |
| `$count` | `bool` | `true` | whether to count the items |

**Returns** `($map is null ? Page<R> : Page<T>)`

### paginateByCursor()

```php
public function paginateByCursor(\Eyrie\Query $query, \Ostrel\Pagination\CursorPagination $pagination, ?\Ostrel\Sorting\Sort $sort = null, ?string $map = null, array $sortFields = []): \Ostrel\Pagination\CursorPage
```

Same as paginate(), with a cursor instead of a page number: the page starts after the item that the cursor points
at, which the database finds in an index, however far it is. The cursor also records the order of the query: one
built for another sort is refused, instead of giving a wrong page.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$query` | `Query<E, R>` |  | the query of the list, with its own conditions and order |
| `$pagination` | `CursorPagination` |  | the cursor and size requested by the client |
| `$sort` | `Sort\|null` | `null` | the sort requested by the client |
| `$map` | `class-string<T>\|null` | `null` | as in paginate() |
| `$sortFields` | `array<string, string>` | `[]` | as in paginate() |

**Returns** `($map is null ? CursorPage<R> : CursorPage<T>)`

## QueryFilter

```php
final class Eyrie\Bridge\Ostrel\QueryFilter
```

Adds the conditions described by an Ostrel filter DTO to an Eyrie query. The DTO is the same as for the
Doctrine bridge of Ostrel: #[FilterBy] chooses the operator and the field, a path such as "author.name".

### apply()

```php
public function apply(\Eyrie\Query $query, object $filter): \Eyrie\Query
```

A condition for each public property with a value: null, an empty list and an empty text are ignored. The properties
of a nested object apply to its field, unless they give theirs.
Text operators ignore the case.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$query` | `Query<E, R>` |  | the query to filter |
| `$filter` | `object` |  | the filter DTO of the request |

**Returns** `Query<E, R>`

## GenerateMigrationCommand

```php
final class Eyrie\Bridge\Console\GenerateMigrationCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Schema\Migrations $migrations)
```

Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$migrations` | `Migrations` |  | the command writes the migrations of this object |

## RunMigrationsCommand

```php
final class Eyrie\Bridge\Console\RunMigrationsCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Schema\Migrations $migrations)
```

Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$migrations` | `Migrations` |  | the command runs the pending migrations of this object |

## MigrationStatusCommand

```php
final class Eyrie\Bridge\Console\MigrationStatusCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Schema\Migrations $migrations)
```

Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$migrations` | `Migrations` |  | the command lists the state of the migrations of this object |

## CheckSchemaCommand

```php
final class Eyrie\Bridge\Console\CheckSchemaCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Schema\Migrations $migrations)
```

Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$migrations` | `Migrations` |  | the command compares the database with the entities of this object |
