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

By default, Eyrie connects to the PostgreSQL, [MySQL](mysql.md), MariaDB or [SQLite](sqlite.md) database of `DATABASE_URL`. To use another one, or to change where the queries are searched:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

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

The [tenant](queries.md#soft-delete-and-tenants) and the [filters](queries.md#filters-for-every-query) depend on the request: build the database of the request when it is needed, from the current user, instead of storing it in a service.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Each call returns a new copy, which shares the connection: nothing passes from one request to the next in worker mode.

## Cache and environments

- The translated queries are stored in `var/cache/<env>/eyrie`.
- In debug, a query is translated again when its file changes. Otherwise the cache is trusted, and cleared with the Symfony cache.
- `cache:warmup`, run by `cache:clear`, translates every query of `paths`: the first request does not pay for it.

## Checking the queries

`bin/console eyrie:lint` translates every query of `paths` and lists those that cannot be translated, with their file and line. It fails when one is found: run it in CI.

## Profiler

In debug, the web profiler shows an Eyrie panel: the statements of the request with their parameters and time, and how many query closures were found in memory, found in the file cache, or translated.

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` and `eyrie:schema:check` manage the tables of the entities: see [Migrations](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
