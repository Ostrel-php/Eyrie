---
title: Symfony
description: Use Eyrie in a Symfony application, with the cache warm-up, a lint command and a profiler panel.
---

Eyrie ships a Symfony bundle, for Symfony 8.2 and later.

## Installation

Eyrie has its own [Symfony Flex][flex] recipe repository, as the contributed recipes of Symfony only accept packages under the MIT or BSD license. Declare it once in the `composer.json` of your application. If it has an `endpoint` list already, for Ostrel for example, add the first address to it:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Then install Eyrie:

```bash
composer require ostrel-php/eyrie
```

The recipe registers the bundle, creates `config/packages/eyrie.yaml` with every option, and shows in `.env` how to define `DATABASE_URL`.

### Without Flex

Register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configuration

By default, Eyrie connects to the PostgreSQL, [MySQL](mysql.md), MariaDB or [SQLite](sqlite.md) database of `DATABASE_URL`. Every key is optional; the values below are the defaults, apart from the examples of `url`, `ignored_tables` and `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** is where the cache warm-up and `eyrie:lint` search the queries, and also where the migrations and `eyrie:schema:check` find the entities. An entity outside of these paths is invisible to the migrations: its table is never created.
- **`url`** accepts `postgresql://`, `mysql://`, `mariadb://` and `sqlite://` URLs. Its query string is ignored, apart from the detection of MariaDB by `serverVersion`: options such as `?sslmode=require` or `?charset=utf8` of a Doctrine `DATABASE_URL` have no effect. See [Connection URLs](configuration.md#connection-urls).

`bin/console config:dump-reference eyrie` prints every key with its description. The [configuration reference](configuration.md#symfony-bundle) gives their types and defaults.

## Using the database

Inject `Eyrie\Database` where you need it:

```php
use Eyrie\Database;

final readonly class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<User> */
    public function adults(): array
    {
        return $this->db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList();
    }
}
```

The service keeps no state tied to a request: it is safe in the worker mode of FrankenPHP.

## Filtering by the current user

The [tenant](soft-delete-and-tenants.md#tenants) and the [filters](queries.md#filters-for-every-query) depend on the request: build the database of the request when it is needed, from the current user, instead of storing it in a service.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() returns a UserInterface, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` throws `Eyrie\Exception\InvalidArgumentException` when the object is neither an entity nor a value stored as an integer or a text, such as a `Uuid` or a backed enum. Each call returns a new copy, which shares the connection: nothing passes from one request to the next in worker mode.

## Cache and environments

- The translated queries are stored in `var/cache/<env>/eyrie`.
- `autoReload` follows `kernel.debug`. In debug, a query is translated again when its file changes. Otherwise the cache is trusted, and cleared with the Symfony cache (`cache:clear`).
- `cache:warmup`, run by `cache:clear`, translates every query of `paths`: the first request does not pay for it. A query that cannot be translated is skipped without failing the warm-up: `eyrie:lint` reports it.
- The warm-up does not open the connection: it runs when the image of a container is built, without a database.

## Checking the queries

`bin/console eyrie:lint` translates every query of `paths` and lists those that cannot be translated, with their file and line. It writes nothing into the cache, and exits with a non-zero code when one is found: run it in CI.

## Profiler

In debug, the web profiler shows an Eyrie panel: the statements of the request with their parameters and time, and how many query closures were found in memory, found in the file cache, or translated. Out of debug, no statement is logged.

The bundle has no option for your own [`QueryLogger`](../api/extension.md#querylogger).

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` and `eyrie:schema:check` manage the tables of the entities: see [Migrations](migrations.md).

The bundle also registers `Eyrie\Schema\Migrations` as a service, built from the configuration above. Inject it to run the migrations from PHP, in a deployment script or a test:

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> the migrations that were run */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

The `Database` service is also available as the public service `eyrie`, an alias of `Eyrie\Database`.

[flex]: https://symfony.com/doc/current/setup/flex.html
