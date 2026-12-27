---
title: Configuration reference
description: "Every setting of Eyrie in one place: the Database and Migrations constructors, the Symfony and Laravel keys, the connection URLs and the commands."
---

This page lists every setting of Eyrie, with its type and its default value, for the three ways of using it: plain PHP, the Symfony bundle and the Laravel service provider. The guides explain when to change them: [Symfony](symfony.md), [Laravel](laravel.md), [Migrations](migrations.md), [Cache and runtimes](runtimes.md).

## The Database object

`new Database()` wraps a connection. The bundle and the service provider create it for you from their configuration.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `pdo` | `\PDO` or `\Closure(): \PDO` | required | The connection, or a closure that opens it. The closure is called for the first statement, and again when a worker finds the connection lost: see [Cache and runtimes](runtimes.md#worker-mode). A `\PDO` object is never replaced. |
| `cacheDir` | `string` | required | Directory of the translated closures, created when missing: one PHP file for each closure, read by opcache. Clear it on each deployment. |
| `autoReload` | `bool` | `true` | Translates a closure again when its source file changes. Use `true` in development and `false` in production. |
| `logger` | `?QueryLogger` | `null` | Receives every statement that succeeded, with its parameters and its duration: see [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` or `sqlite`. Needed with a closure, which is read as `pgsql` without it. With a `\PDO` object, the driver is read from the connection: leave it out. |

The driver decides the SQL dialect before the connection is opened. Two mistakes throw:

- A `driver` that differs from the one of a `\PDO` object throws `Eyrie\Exception\InvalidArgumentException` in the constructor.
- A closure that opens a connection of another driver than the declared one (for example a MySQL connection without `driver: 'mysql'`) throws `Eyrie\Exception\LogicException` when the first statement opens it.

Creating a `Database` with a closure sends nothing to the database: the connection is opened by the first statement. See the [API reference](../api/database.md#constructor).

## The Migrations object

`new Migrations()` describes where the entities and the migrations are. The bundle and the service provider build it from the keys of the next sections; without a framework, the `eyrie.php` file returns it (see [Migrations](migrations.md#without-a-framework)).

| Parameter | Type | Default | Symfony key | Laravel key |
|---|---|---|---|---|
| `db` | `Database` | required | (the `Database` service) | (the `Database` singleton) |
| `directory` | `string` | required | `migrations` | `migrations` |
| `paths` | `list<string>` | required | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory`:** where the `.sql` migrations are written and read. It is created when missing.
- **`paths`:** the files or directories that hold the entities. The migrations and the schema check only know the entities found there: an entity outside of these paths is invisible to them, and its table is never created.
- **`ignoredTables`:** tables that are never compared, even when an entity uses them. Names, or patterns with `*`, such as `messenger_*`.
- **`ignoredColumns`:** columns that are never compared, written `table.column`, or a pattern such as `*.legacy_*`. A value without a dot throws `Eyrie\Exception\InvalidArgumentException`.
- **`functions`:** the directory of the functions and procedures of the database, one for each `.sql` file: see [Functions and triggers](database.md).
- **`ignoredFunctions`:** functions and triggers whose removal is never proposed. Names or patterns.

See the [API reference](../api/migrations.md#constructor).

## Symfony bundle

The keys of `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` prints the same reference from your installed version.

| Key | Type | Default | Description |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | Connection URL: see [Connection URLs](#connection-urls). It cannot be empty. |
| `persistent` | `bool` | `false` | Keeps the connection of a php-fpm process for its next requests: see [Persistent connections](runtimes.md#persistent-connections). |
| `request_database` | `string` | `Eyrie\Database` | The service giving the database of a request to the controller arguments and to `#[UniqueEntity]`: an `Eyrie\Database` with `shared: false`. See [The database of a request](symfony.md#the-database-of-a-request). |
| `documents` | `?string` | `null` | URL of MongoDB, which names the database, for the [document mapper](documents.md). Without it, there is no `DocumentStore` service. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | The same as `request_database`, for the documents. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | Where the entities are, for the migrations and the schema check, and where the cache warm-up and `eyrie:lint` search the queries. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Directory of the SQL migrations. It cannot be empty. |
| `ignored_tables` | `list<string>` | `[]` | See `ignoredTables` above. |
| `ignored_columns` | `list<string>` | `[]` | See `ignoredColumns` above. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | See `functions` above. |
| `ignored_functions` | `list<string>` | `[]` | See `ignoredFunctions` above. |

Some settings are not keys: they follow `kernel.debug`.

| Setting | With `kernel.debug: true` | With `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | the logger of the profiler panel | none |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

The bundle has no key for your own `QueryLogger`.

## Laravel service provider

The keys of `config/eyrie.php`, published with `php artisan vendor:publish --tag=eyrie-config`.

| Key | Type | Default | Environment variable | Description |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | Connection URL: see [Connection URLs](#connection-urls). When empty, the connection below is used. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Name of a connection of `config/database.php`. When empty, the default connection (`database.default`) is used. |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Keeps the connection of a php-fpm process for its next requests. `EYRIE_PERSISTENT=true` enables it: Laravel reads `true` and `false` in a `.env` file as booleans. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL of MongoDB, which names the database, for the [document mapper](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | Where the entities are, for the migrations and the schema check, and where `eyrie:warm` searches the queries. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | The `cacheDir` of the `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Directory of the SQL migrations. |
| `ignored_tables` | `list<string>` | `[]` | | See `ignoredTables` above. |
| `ignored_columns` | `list<string>` | `[]` | | See `ignoredColumns` above. |
| `functions` | `?string` | `database_path('functions')` | | See `functions` above. |
| `ignored_functions` | `list<string>` | `[]` | | See `ignoredFunctions` above. |

`autoReload` follows `app.debug` (`APP_DEBUG`). The service provider sets no logger.

The connection is chosen in this order:

1. `eyrie.url`, when it is not empty.
2. Otherwise, the connection named by `eyrie.connection`, or the default connection. If this connection has a non-empty `url`, the URL is used.
3. Otherwise, its `driver`, `host`, `port`, `database`, `username` and `password`. The driver must be `pgsql`, `mysql`, `mariadb` or `sqlite`; another one throws `Eyrie\Exception\InvalidArgumentException` when the connection is opened. The other keys of the connection, such as `charset`, `sslmode` or `options`, are not read.

## Connection URLs

The Symfony `url`, the Laravel `url` and `Eyrie\Bridge\ConnectionFactory::fromUrl()` accept these URLs:

| Database | URL | Notes |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | The schemes `postgres://` and `pgsql://` work too. The port is 5432 by default. |
| MySQL | `mysql://user:password@host:3306/database` | The port is 3306 by default. |
| MariaDB | `mariadb://user:password@host:3306/database` | Or a `mysql://` URL whose query string has a `serverVersion` that contains `mariadb`, such as `?serverVersion=11.8.10-MariaDB`, as Doctrine writes it. |
| SQLite, relative file | `sqlite:///var/app.db` | Three slashes: the path `var/app.db` is relative to the current working directory of the process. |
| SQLite, absolute file | `sqlite:////srv/app/var/app.db` | Four slashes: the path is `/srv/app/var/app.db`. In Symfony, `sqlite:///%kernel.project_dir%/var/app.db` gives an absolute path too: the default `%env(resolve:DATABASE_URL)%` replaces the parameter, which starts with a slash. |
| SQLite, in memory | `sqlite:///:memory:` | The database ends with its connection. |

- **The host** is `localhost` when the URL has none.
- **The user and the password** are URL-encoded: write `%40` for `@`, `%2F` for `/`, `%3A` for `:`.
- **The query string is ignored.** Its only use is the detection of MariaDB by `serverVersion`. Options such as `?sslmode=require`, `?charset=utf8` or `?serverVersion=16` have no effect. A `DATABASE_URL` written for Doctrine is accepted as it is, but its options are not applied.
- **Another scheme** throws `Eyrie\Exception\InvalidArgumentException` when the connection is opened. A failed connection throws `\PDOException`.

## PDO options set by the integrations

`ConnectionFactory`, used by the bundle and the service provider, opens the connection with these settings. Without a framework, set them yourself when they matter (see [MySQL and MariaDB](mysql.md)).

| Setting | Databases | Why |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | all | PDO throws `\PDOException` on errors. PHP 8 already does it by default. |
| `\PDO::ATTR_PERSISTENT` | all | The value of `persistent`. |
| `charset=utf8mb4` in the DSN | MySQL, MariaDB | Eyrie refuses a connection with another character set. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` counts the rows found, as the other databases do, and not only the rows whose values change. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | With several statements in one text, PDO would only report the errors of the first one. |

See the [API reference](../api/bridges.md#connectionfactory).

## Commands

The same tasks have different names in each integration. Without a framework, `vendor/bin/eyrie` only provides the commands of the migrations and of the indexes, and needs `symfony/console`.

| Task | Symfony | Laravel | Without a framework |
|---|---|---|---|
| Generate a migration | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Run the pending migrations | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| List the migrations and their state | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Check the database against the entities | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Check the indexes of the [documents](documents.md#indexes) | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Create the missing indexes | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Check that every query can be translated | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` in a script: see [Cache and runtimes](runtimes.md#without-a-framework) |
| Translate the queries into the cache | `bin/console cache:warmup` (also run by `cache:clear`) | `php artisan eyrie:warm` (also run by `php artisan optimize`) | `$db->warm()` in a script |
| Clear the translated queries | `bin/console cache:clear` | `php artisan eyrie:clear` (also run by `php artisan optimize:clear`) | delete the files of the cache directory |

- `eyrie:migrations:generate` and `eyrie:schema:check` take the option `--detect-removed-entities`: see [Migrations](migrations.md#removing-or-renaming-an-entity).
- `eyrie:lint` only checks: it writes nothing into the cache. `php artisan eyrie:warm` checks and writes. Both exit with a non-zero code when a query cannot be translated.
- `cache:warmup` in Symfony skips the queries that cannot be translated without failing: run `eyrie:lint` in CI to find them.
