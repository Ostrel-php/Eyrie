---
title: Symfony
description: Use Eyrie in a Symfony application, with the cache warm-up, a lint command and a profiler panel.
---

Eyrie ships a Symfony bundle, for Symfony 8.2 and later.

## Installation

Register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

By default, Eyrie connects to the PostgreSQL database of `DATABASE_URL`. To use another one, or to change where the queries are searched:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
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
