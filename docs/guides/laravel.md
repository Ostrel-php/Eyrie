---
title: Laravel
description: Use Eyrie in a Laravel application, including Octane, with the cache warm-up in php artisan optimize.
---

Eyrie ships a service provider for Laravel 13. Laravel discovers it when the package is installed.

## Configuration

Eyrie uses the database connection of `config/database.php`, which must be a `pgsql`, [`mysql`](mysql.md), `mariadb` or [`sqlite`](sqlite.md) connection: the default one, or the one named by `EYRIE_CONNECTION`. `EYRIE_DATABASE_URL` sets a URL instead.

To change the other settings, publish the configuration:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection on php-fpm
    'paths' => [app_path()],                              // where the warm-up searches the queries
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),
    'ignored_tables' => ['telescope_*'],
    'ignored_columns' => ['users.legacy_code'],
    'functions' => database_path('functions'),
    'ignored_functions' => [],
];
```

## Using the database

Inject `Eyrie\Database`, or resolve it with `app(Eyrie\Database::class)`:

```php
use Eyrie\Database;

final class UserController
{
    public function index(Database $db): array
    {
        return $db->from(User::class)->where(fn(User $u) => $u->age >= 18)->select(fn(User $u) => ['email' => $u->email])->toList();
    }
}
```

`Database` is a singleton that keeps no state tied to a request: it is safe with Octane.

## Filtering by the current user

The [tenant](queries.md#soft-delete-and-tenants) and the [filters](queries.md#filters-for-every-query) depend on the request: build the database of the request when it is needed, from the current user, instead of storing it in a singleton.

```php
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Each call returns a new copy, which shares the connection: nothing passes from one request to the next with Octane.

## Cache

- With `APP_DEBUG=true`, a query is translated again when its file changes. Otherwise the cache is trusted.
- `php artisan eyrie:warm` translates every query of `paths`, and lists those that cannot be translated, with their file and line. It fails when one is found: run it in CI.
- `php artisan optimize` runs `eyrie:warm`, and `php artisan optimize:clear` runs `eyrie:clear`, which removes the translated queries.

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` and `eyrie:schema:check` manage the tables of the entities: see [Migrations](migrations.md).
