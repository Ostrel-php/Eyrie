---
title: Laravel
description: Use Eyrie in a Laravel application, including Octane, with the cache warm-up in php artisan optimize.
---

Eyrie ships a service provider for Laravel 13.

## Installation

```bash
composer require ostrel-php/eyrie
```

Laravel discovers the service provider, `Eyrie\Bridge\Laravel\EyrieServiceProvider`, through the `extra.laravel.providers` entry of the `composer.json` of Eyrie: there is nothing to register. If your application disables package discovery, add the provider to `bootstrap/providers.php`.

## Configuration

Eyrie uses a database connection of `config/database.php`, which must be a `pgsql`, [`mysql`](mysql.md), `mariadb` or [`sqlite`](sqlite.md) connection. It is chosen in this order:

1. `EYRIE_DATABASE_URL`, a URL such as `postgresql://app:secret@localhost:5432/app`, when it is set.
2. Otherwise, the connection named by `EYRIE_CONNECTION`, or the default connection of Laravel. When this connection has a `url`, the URL is used.
3. Otherwise, its `driver`, `host`, `port`, `database`, `username` and `password`. Its other keys, such as `charset` or `options`, are not read.

A URL accepts the schemes `postgresql://`, `mysql://`, `mariadb://` and `sqlite://`. Its query string is ignored, apart from the detection of MariaDB by `serverVersion`: `?sslmode=require` has no effect. See [Connection URLs](configuration.md#connection-urls).

To change the other settings, publish the configuration:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection of each php-fpm process
    'documents' => env('EYRIE_DOCUMENTS_URL'),             // MongoDB: see Documents of MongoDB below
    'paths' => [app_path()],                              // the entities, and the queries to warm up
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),               // directory of the SQL migrations
    'ignored_tables' => ['telescope_*'],                  // default: []
    'ignored_columns' => ['users.legacy_code'],           // default: []
    'functions' => database_path('functions'),            // functions and procedures, one .sql file each
    'ignored_functions' => [],
];
```

- **`paths`** is where `eyrie:warm` searches the queries, and also where the migrations and `eyrie:schema:check` find the entities. An entity outside of these paths is invisible to the migrations: its table is never created.
- **`EYRIE_PERSISTENT=true`** in `.env` enables persistent connections: Laravel reads `true` and `false` as booleans. See [Persistent connections](runtimes.md#persistent-connections).
- **`APP_DEBUG`** decides whether a query is translated again when its file changes: see [Cache](#cache).

The [configuration reference](configuration.md#laravel-service-provider) gives the type and the default value of each key.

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

In `php artisan tinker`, a query throws `Eyrie\Exception\UntranslatableExpression`: Eyrie reads the closures from their file, and the closures of tinker have none, as they come from `eval()`. Call a method of a class of the application instead, such as `app(UserRepository::class)->adults()`.

## Filtering by the current user

The [tenant](soft-delete-and-tenants.md#tenants) and the [filters](queries.md#filters-for-every-query) depend on the request: build the database of the request when it is needed, from the current user, instead of storing it in a singleton.

```php
use App\Entities\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user(); // null when nobody is logged in

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

`User` is the class of the `model` of `config/auth.php`, here an entity of the [driver `eyrie`](#authentication), which loads its relation marked with `#[Tenant]`. Without a user, this is the database without a tenant: the public pages work, and a query on an entity with a `#[Tenant]` throws, never returning the rows of every tenant.

Each call returns a new copy, which shares the connection: nothing passes from one request to the next with Octane.

## Entities in routes

Laravel resolves the Eloquent models of a route by itself, not the entities. Tell it how to find one:

```php
// app/Providers/AppServiceProvider.php, in boot()
use App\Entities\Post;
use Eyrie\Database;
use Illuminate\Support\Facades\Route;

Route::bind('post', fn(string $id) => app(Database::class)
    ->from(Post::class)
    ->where(fn(Post $p) => $p->id === (int) $id)
    ->first() ?? abort(404));
```

```php
// routes/web.php
Route::get('/posts/{post}', fn(Post $post) => $post->title);
```

For an entity with a [`#[Tenant]`](soft-delete-and-tenants.md#tenants), use the database of the request: `app(TenantDatabase::class)->get()`.

## Validation

The rules `Unique` and `Exists` of Eyrie read a property of an entity, with the messages of the `unique` and `exists` rules of Laravel:

```php
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;

$request->validate([
    'email' => ['required', 'email', new Unique(User::class, 'email')],
    'category' => ['required', new Exists(Category::class, 'id')],
]);
```

- `ignore:` gives the entity being updated, which may keep its value: `new Unique(User::class, 'email', ignore: $user)`.
- `Unique` reads the same rows as the unique key of the database: the ones that a filter hides, and the ones deleted with a [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), unless the `#[Unique]` leaves them out, with `where: 'deleted_at IS NULL'`.
- A value that the property cannot hold, such as `abc` for an `int`, exists nowhere: `Exists` refuses it, and `Unique` leaves it to the other rules.
- `db:` gives the database of the request, for a tenant or [filters](queries.md#filters-for-every-query): `new Unique(User::class, 'email', db: $tenantDatabase->get())`. The value is then unique in this tenant, or in every tenant with `$db->allTenants()`.
- Keep the [`#[Unique]`](migrations.md#describing-the-tables) of the database: two requests can run the rule at the same time, before either writes.

## Authentication

The driver `eyrie` loads the users from an entity:

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eyrie',
        'model' => App\Entities\User::class,
    ],
],
```

The entity implements `Illuminate\Contracts\Auth\Authenticatable`. Its names are the ones of the properties, and `getAuthIdentifier()` returns the value of the one named by `getAuthIdentifierName()`:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;
use Illuminate\Contracts\Auth\Authenticatable;

#[Entity(table: 'users')]
final class User implements Authenticatable
{
    public private(set) int $id;

    public ?string $rememberToken = null;

    public function __construct(#[Unique] public string $email, public string $password)
    {
    }

    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): int { return $this->id; }
    public function getAuthPasswordName(): string { return 'password'; }
    public function getAuthPassword(): string { return $this->password; }
    public function getRememberTokenName(): string { return 'rememberToken'; }
    public function getRememberToken(): ?string { return $this->rememberToken; }
    public function setRememberToken($value): void { $this->rememberToken = $value; }
}
```

`Auth::attempt(['email' => $email, 'password' => $password])` finds the user by the properties given, apart from the password. The remember token, and a password hashed again when the configuration changes, are written alone, in their column. A `readonly` password keeps its previous hash: make it `private(set)`. The user is loaded with the relation marked with `#[Tenant]`, and no other one.

The provider reads the users of **every tenant**, as the tenant usually comes from the user. The address must then be unique among all of them: two users found throw an `Eyrie\Exception\LogicException`.

## Cache

- With `APP_DEBUG=true`, a query is translated again when its file changes. Otherwise the cache is trusted.
- `php artisan eyrie:warm` translates every query of `paths` into `cache_path`, and lists those that cannot be translated, with their file and line. It exits with a non-zero code when one is found: run it in CI and on deployment.
- `php artisan optimize` runs `eyrie:warm`, and `php artisan optimize:clear` runs `eyrie:clear`, which removes the translated queries. `optimize` may show the warm-up as done even when a query cannot be translated: in CI and in deployment scripts, run `php artisan eyrie:warm` on its own, which fails.
- Laravel has no `eyrie:lint`: `eyrie:warm` checks the queries too. The [configuration reference](configuration.md#commands) maps the commands of each integration.

The service provider sets no [`QueryLogger`](../api/extension.md#querylogger).

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` and `eyrie:schema:check` manage the tables of the entities: see [Migrations](migrations.md). They are separate from the migrations of Laravel, `php artisan migrate`, and keep their files in `database/eyrie` by default.

The service provider also registers `Eyrie\Schema\Migrations` as a singleton, built from the configuration: resolve it to run the migrations from PHP, with `app(Eyrie\Schema\Migrations::class)->run()`.

## Documents of MongoDB

The [document mapper](documents.md), still experimental, has its own connection. Its URL names the database:

```bash
# .env
EYRIE_DOCUMENTS_URL="mongodb://user:password@mongodb:27017/shop?replicaSet=rs0"
```

Inject `Eyrie\Document\DocumentStore` where you need it: a singleton, as `Database`.

- The driver `eyrie` of `config/auth.php` and the rules `Unique` and `Exists` read the attribute of the class, `#[Entity]` or `#[Document]`, to choose the database. Their `db:` accepts a `DocumentStore`, such as the one of a tenant.
- `eyrie:warm` includes the queries on the documents.
- `eyrie:indexes:check` and `eyrie:indexes:create` replace the migrations: see [Indexes](documents.md#indexes).

The user and the password of the URL are the ones of the database that it names. When they are defined in `admin`, as in the Docker image of MongoDB, add `authSource=admin` to its options.
