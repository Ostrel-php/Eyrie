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

By default, Eyrie connects to the PostgreSQL, [MySQL](mysql.md), MariaDB or [SQLite](sqlite.md) database of `DATABASE_URL`. Every key is optional; the values below are the defaults, apart from the examples of `url`, `documents`, `ignored_tables` and `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    request_database: Eyrie\Database             # the database of controller arguments and of UniqueEntity
    documents: '%env(MONGODB_URL)%'              # default: null, see Documents of MongoDB below
    request_documents: Eyrie\Document\DocumentStore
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
        $user = $this->security->getUser(); // null when nobody is logged in

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Without a user, this is the database without a tenant: the public pages work, and a query on an entity with a `#[Tenant]` throws, never returning the rows of every tenant. `$user->tenant` must be loaded: the [provider `eyrie`](#authentication) loads the relation marked with `#[Tenant]`.

`forTenant()` throws `Eyrie\Exception\InvalidArgumentException` when the object is neither an entity nor a value stored as an integer or a text, such as a `Uuid` or a backed enum. Each call returns a new copy, which shares the connection: nothing passes from one request to the next in worker mode.

## Entities in controllers

A controller argument typed with an entity receives the one named by the route. Its primary key is the parameter of the route with the name of the argument, or `id`:

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Another property is named in the route, before the argument, with the [syntax of Symfony][route-mapping]:

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

`#[MapEntity]` of Eyrie names another parameter, or several properties:

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- An entity that is not found gives a 404, whose text in development is the `message:` of `#[MapEntity]`. An argument that can be null, `?Post $post`, receives `null`.
- The comment above is read by its own primary key: nothing checks that it belongs to the post. Compare them in the controller when it matters.
- An entity whose primary key has several columns needs a `mapping:`. A relation, such as `shop` above, is given by the primary key of its entity.
- A resolver of your own for an entity comes first when the route only has an `id`: it has a priority of 0 by default, and this one -10. When the route names the argument, as `{post}` or `{slug:post}`, or with `#[MapEntity]`, Eyrie comes first, at 110.
- The relations are not loaded, except the ones of `include:`, such as `#[MapEntity(include: ['author', 'comments.author'])]`. Query the entity in the controller when a closure of [`include()`](relations.md#loading-relations) is needed, to load a part of a collection.
- `#[MapEntity(disabled: true)]` leaves the argument to the other resolvers. A class that is not an entity of Eyrie is always left to them, such as an entity still mapped by Doctrine.

## Unique values

`#[UniqueEntity]` checks, during the [validation][validation], that no other entity has the same value. It needs `symfony/validator`:

```php
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'users')]
#[UniqueEntity(['email'], message: 'The address {{ value }} is already used.')]
final class User
{
    public private(set) int $id;

    #[Unique]
    public string $email;
}
```

Several properties are unique together: `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. An entity with a `null` in one of them is valid, unless `ignoreNull: false`. An entity read from the database may keep its own value: it is recognized by its primary key, which the constraint cannot check for this reason.

The check reads the same rows as the unique key of the database:

- the ones that a [filter](queries.md#filters-for-every-query) hides;
- the ones deleted with a [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), unless the `#[Unique]` leaves them out, with `where: 'deleted_at IS NULL'`;
- in the tenant of the request, or in every tenant with `allTenants: true`.

Keep the [`#[Unique]`](migrations.md#describing-the-tables) of the database: two requests can run the check at the same time, before either writes.

## Authentication

The provider `eyrie` loads the users from an entity that implements `UserInterface`, and `PasswordAuthenticatedUserInterface` when it has a password. It needs `symfony/security-bundle`:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # what getUserIdentifier() returns
                password_property: password   # optional
```

- With a session, the user is read again on each request, by primary key.
- `password_property` names the property holding the hash. When the algorithm or its cost changes, Symfony hashes the password again at the next login, and Eyrie writes this column alone. Without it, or when the property is `readonly`, the previous hash is kept: make it `private(set)`.
- The user is loaded with the relation marked with `#[Tenant]`, and no other one. An entity with its own `__serialize()` must keep its primary key in the session.
- The provider reads the users of **every tenant**, as the tenant usually comes from the user. `property` must then be unique among all of them: two users found throw an `Eyrie\Exception\LogicException`. Put a `#[Unique]` on this property alone, which `eyrie:schema:check` reports as it does not contain the tenant, and `#[UniqueEntity(['email'], allTenants: true)]`. When an address can be used by several tenants, write a [provider of your own][user-provider], which finds the tenant first, such as from the host.

## The database of a request

`#[MapEntity]` and `#[UniqueEntity]` read the `Eyrie\Database` service. An entity with a [`#[Tenant]`](soft-delete-and-tenants.md#tenants) throws there, as the tenant is not chosen. Give them the database of the request, here the one of the `TenantDatabase` [above](#filtering-by-the-current-user):

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # one for each use: never kept for the next request

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

A post of another tenant is then a 404, and an address is unique in its tenant. The [filters](queries.md#filters-for-every-query) of `filtered()` hide the entities of the arguments in the same way; `#[UniqueEntity]` reads the rows that they hide.

## Entities in forms

A `ChoiceType` lists entities, without a type of its own:

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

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

## Documents of MongoDB

The [document mapper](documents.md), still experimental, has its own connection. Its URL names the database:

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Inject `Eyrie\Document\DocumentStore` where you need it. An application that only uses MongoDB does not have to define `DATABASE_URL`.

What this page describes for the entities also applies to the documents:

- `#[MapEntity]`, `#[UniqueEntity]` and the provider `eyrie` read the attribute of the class, `#[Entity]` or `#[Document]`, to choose the database. `request_documents` is the counterpart of `request_database`, with a service of the class `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` and the profiler panel include the queries on the documents.
- `eyrie:indexes:check` and `eyrie:indexes:create` replace the migrations: see [Indexes](documents.md#indexes).

The user and the password of the URL are the ones of the database that it names. When they are defined in `admin`, as in the Docker image of MongoDB, add `authSource=admin` to its options.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
