---
title: Cache and runtimes
description: How Eyrie caches its queries on php-fpm and FrankenPHP, including worker mode.
---

Eyrie runs on php-fpm behind nginx, on [FrankenPHP][frankenphp] in classic mode, and on FrankenPHP in worker mode. Each runtime has been checked with PHP 8.4, 8.5 and 8.6.

## How a query is cached

Translating a closure means reading and parsing its source file: a few milliseconds, done once per closure. The result is kept at two levels:

| Level | Lifetime | Used by |
|---|---|---|
| Memory | The process | Worker mode, after the first request |
| PHP files in the cache directory | Until the cache is cleared | php-fpm and FrankenPHP classic mode, shared by every process through opcache |

A closure is identified by its place in the source code, so nothing is parsed again once the cache is warm. Building a query with four closures then takes about 5 µs from memory and 15 µs from the file cache.

## Warming up the cache

The first request using a closure pays for its translation. To pay it on deployment instead, translate every query of the application into the cache:

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

The Symfony bundle does it on `cache:warmup`, and the Laravel service provider on `php artisan optimize`. The warm-up finds the closures written directly in a query (`->where(fn(User $u) => ...)`) whose parameter is typed with an entity. A closure stored in a variable first is translated when it first runs.

The closures that cannot be translated are reported with their file and line: run `bin/console eyrie:lint` or `php artisan eyrie:warm` in CI to find them before production. The [configuration reference](configuration.md#commands) maps these commands for each integration.

### Without a framework

On each deployment, clear the cache directory, then warm it up. A small script does both, and exits with a non-zero code when a query cannot be translated, which stops the deployment:

```php
<?php
// bin/warm.php
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$cacheDir = dirname(__DIR__).'/var/eyrie';

// the translated closures of the previous version
array_map(unlink(...), glob($cacheDir.'/*.php') ?: []);

// the closure is not called: warming up does not need the database
$db = new Database(static fn (): \PDO => throw new \LogicException('Not needed to warm up'), $cacheDir, autoReload: false, driver: 'pgsql');

$result = $db->warm([dirname(__DIR__).'/src']);
foreach ($result['errors'] as $error) {
    fwrite(\STDERR, $error."\n");
}
echo $result['compiled']." query closure(s) translated\n";

exit([] === $result['errors'] ? 0 : 1);
```

```bash
php bin/warm.php
```

Give the same `driver` as the application: the SQL written into the cache depends on it. Run the script as the user that runs PHP, or make the cache directory writable by it.

## Development and production

By default, Eyrie checks the modification date of the source file and translates a closure again when its file changes. In production, disable this check and clear the cache directory on each deployment:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

With `autoReload: false`, a closure whose file changed keeps its previous translation until the cache is cleared. The Symfony bundle follows `kernel.debug`, and the Laravel service provider `APP_DEBUG`.

## Persistent connections

On php-fpm, each request opens its own connection to PostgreSQL: about 5 ms, often more than the queries of the page. A persistent connection is kept by the php-fpm process for its next requests:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

In Laravel, set `EYRIE_PERSISTENT=true`. Without a framework, give `[\PDO::ATTR_PERSISTENT => true]` to the `PDO` object created in the closure received by `Database`:

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

A persistent connection may still hold the state of the previous request. Eyrie prepares it each time its closure returns a connection, which happens at the first statement of each `Database` object, so once per request on php-fpm:

- **PostgreSQL:** `DISCARD ALL`, when the connection is persistent. It drops the temporary tables, the prepared statements, the session settings and the advisory locks of the previous request.
- **MySQL and MariaDB:** the session settings of Eyrie are set again (SQL mode, UTC time zone, collation). The temporary tables and the user variables of the previous request are kept.
- **SQLite:** the foreign keys are enabled, and the PHP functions of Eyrie are registered.

If preparing the connection fails with a `\PDOException`, as with a persistent connection closed by the server, Eyrie calls the closure once more and prepares the new connection. A connection given as a `PDO` object, instead of a closure, is prepared once in the constructor, without `DISCARD ALL`.

PostgreSQL then holds one connection for each php-fpm process: its `max_connections` must be higher than their number. Worker mode keeps its connection anyway.

## Worker mode

In worker mode, create the `Database` object once, before the request loop:

```php
use Eyrie\Database;

// pgsql by default: add driver: 'mysql', 'mariadb' or 'sqlite' for the other databases. A closure that opens a connection
// of another driver throws Eyrie\Exception\LogicException at the first statement.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie keeps nothing tied to a request: its memory cache only holds translated closures, and their number is bounded by your source code, so memory stays stable from one request to the next.

Eyrie opens the connection for the first statement: creating the `Database` object does not need the database.

The database may close the connection of a worker: a restart, a timeout, a proxy. Given a closure that creates the connection, as above, Eyrie checks it before a statement that follows a second of inactivity or an error, and opens it again when it is lost. No statement is run twice, and a transaction never continues on another connection: the statement that loses its connection throws its `PDOException`. A `PDO` object given instead of the closure is never replaced.

In detail, before a statement that runs outside of a transaction opened by Eyrie, the connection is checked with `SELECT 1` when the previous statement failed, or when no statement ran for more than one second and no transaction is open on the connection. If the check fails, the closure is called again and the new connection is prepared as described in [Persistent connections](#persistent-connections). Inside `$db->transaction()`, the connection is never checked nor replaced.

The Symfony bundle and the Laravel service provider give such a closure. Open your transactions with `$db->transaction()`, not on the `PDO` object, so that Eyrie knows about them.

[frankenphp]: https://frankenphp.dev/
