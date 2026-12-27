---
title: "Bridges"
description: "The classes of the integrations: Symfony, Laravel, connection URLs, Ostrel and the console commands."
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

## LazyLoadRecorder

```php
final class Eyrie\Bridge\Doctrine\LazyLoadRecorder implements \Doctrine\DBAL\Driver\Middleware
```

Records the relations that Doctrine loads when the code reads them, for `eyrie-port`: a middleware of DBAL to enable while
the tests of the application run, before it is converted. Neither the SQL nor the values are recorded.

### Constructor

```php
public function __construct(string $file)
```

Creates the middleware, to register in the configuration of DBAL.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$file` | `string` |  | where the lazy loads are added, one on each line |

### wrap()

```php
public function wrap(\Doctrine\DBAL\Driver $driver): \Doctrine\DBAL\Driver
```

Listens to the statements of a connection: called by DBAL.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$driver` | `Driver` |  | the driver of the connection |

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

## CheckIndexesCommand

```php
final class Eyrie\Bridge\Console\CheckIndexesCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Document\Indexes $indexes)
```

Register it in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$indexes` | `Indexes` |  | the command compares the database with the documents of this object |

## CreateIndexesCommand

```php
final class Eyrie\Bridge\Console\CreateIndexesCommand extends \Symfony\Component\Console\Command\Command
```

Used by Symfony, by Laravel and by vendor/bin/eyrie.

### Constructor

```php
public function __construct(\Eyrie\Document\Indexes $indexes)
```

Register it in an application of the Symfony console, as vendor/bin/eyrie does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$indexes` | `Indexes` |  | the command creates the indexes of the documents of this object |

## MapEntity

```php
attribute Eyrie\Bridge\Symfony\Attribute\MapEntity extends \Symfony\Component\HttpKernel\Attribute\ValueResolver
```

How an entity of a controller argument is found from the parameters of the route. Without it, its primary key is the
parameter named as the argument, or `id`, and `{slug:post}` finds the argument `$post` by its property `slug`.

**Applies to:** a parameter

### Options

```php
public function __construct(?string $id = null, array $mapping = [], ?string $message = null, bool $disabled = false, array $include = [])
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$id` | `string\|null` | `null` | the parameter of the route holding the primary key, such as `post_id` |
| `$mapping` | `array<string, string>` | `[]` | properties of the entity by parameter of the route, instead of the primary key: `['slug' => 'slug']` |
| `$message` | `string\|null` | `null` | the message of the 404 when no entity is found, shown in development |
| `$disabled` | `bool` | `false` | leaves the argument to the other resolvers |
| `$include` | `list<string>` | `[]` | the relations to load with the entity: `['author', 'comments.author']` |

## UniqueEntity

```php
attribute Eyrie\Bridge\Symfony\Validator\UniqueEntity extends \Symfony\Component\Validator\Constraint
```

No other entity has the same values for these properties: `#[UniqueEntity(['email'])]` on the entity. The check reads the
rows as the unique key of the database does: without the filters, and with the deleted ones unless the `#[Unique]` leaves
them out. A `#[Unique]` is still needed, as two requests can run this check at the same time.

**Applies to:** a class, repeatable

### Options

```php
public function __construct(array $fields, string $message = 'This value is already used.', ?string $errorPath = null, bool $ignoreNull = true, bool $allTenants = false, ?array $groups = null, mixed $payload = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$fields` | `non-empty-list<string>` |  | the properties whose values must be unique together, other than the whole primary key, which tells the entity from the others |
| `$message` | `string` | `'This value is already used.'` | the message of the violation, which can use `{{ value }}` |
| `$errorPath` | `string\|null` | `null` | the property that receives the violation, the first of $fields by default |
| `$ignoreNull` | `bool` | `true` | whether an entity with a null in $fields is valid, as for a unique index |
| `$allTenants` | `bool` | `false` | whether the values are unique among all the tenants, such as the email that identifies a user, instead of the tenant of the request |
| `$groups` | `list<string>\|null` | `null` | the validation groups, as for any constraint |
| `$payload` | `mixed` | `null` | data of the application attached to the constraint |

## Symfony: EntityUserProvider

```php
final class Eyrie\Bridge\Symfony\Security\EntityUserProvider implements \Symfony\Component\Security\Core\User\UserProviderInterface, \Symfony\Component\Security\Core\User\PasswordUpgraderInterface
```

Loads the user of the application from its entity, or its document: the provider `eyrie` of `security.yaml`. It reads the
users of every tenant, since the tenant usually comes from the user.

### Constructor

```php
public function __construct(\Eyrie\Database|\Eyrie\Document\DocumentStore $db, string $class, string $property, ?string $passwordProperty = null)
```

Created from `security.yaml`, or by a provider of the application that calls this one.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$db` | `Database\|DocumentStore` |  | read for every tenant |
| `$class` | `class-string<T>` |  | the entity, or the document, of the users |
| `$property` | `string` |  | the property holding their identifier, such as `email` |
| `$passwordProperty` | `string\|null` | `null` | the property holding the hash of their password, to write a new one when the algorithm changes: null to keep the previous hash |

### loadUserByIdentifier()

```php
public function loadUserByIdentifier(string $identifier): \Symfony\Component\Security\Core\User\UserInterface
```

The user with this identifier.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$identifier` | `string` |  | the value of the property, such as an email |

**Throws** `UserNotFoundException`: when no user has it

**Throws** `LogicException`: when several users have it

### refreshUser()

```php
public function refreshUser(\Symfony\Component\Security\Core\User\UserInterface $user): \Symfony\Component\Security\Core\User\UserInterface
```

The user of the session, read again by primary key.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$user` | `UserInterface` |  | the user as it was in the session |

**Throws** `UnsupportedUserException`: when it is of another class

**Throws** `UserNotFoundException`: when it was deleted

### supportsClass()

```php
public function supportsClass(string $class): bool
```

Whether this provider loads the users of a class.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `string` |  | the class of a user |

### upgradePassword()

```php
public function upgradePassword(\Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
```

Writes a password hashed again, in its column alone. Does nothing without a password property.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$user` | `PasswordAuthenticatedUserInterface` |  | the user, which receives the hash |
| `$newHashedPassword` | `string` |  | the new hash |

## Laravel: EntityUserProvider

```php
final class Eyrie\Bridge\Laravel\Auth\EntityUserProvider implements \Illuminate\Contracts\Auth\UserProvider
```

Loads the user of the application from its entity, or its document: the driver `eyrie` of the providers of
`config/auth.php`. The class implements Authenticatable, whose names are the ones of its properties. It reads the users of
every tenant, since the tenant usually comes from the user.

### Constructor

```php
public function __construct(\Eyrie\Database|\Eyrie\Document\DocumentStore $db, \Illuminate\Contracts\Hashing\Hasher $hasher, string $class)
```

Created from `config/auth.php`, or by a provider of the application that calls this one.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$db` | `Database\|DocumentStore` |  | read for every tenant |
| `$hasher` | `Hasher` |  | the hasher of Laravel, which checks the passwords |
| `$class` | `class-string<Authenticatable>` |  | the entity, or the document, of the users |

### retrieveById()

```php
public function retrieveById($identifier): ?\Illuminate\Contracts\Auth\Authenticatable
```

The user with this identifier, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$identifier` | `mixed` |  | the value kept in the session, the one of getAuthIdentifier() |

**Throws** `LogicException`: when getAuthIdentifierName() is not a property stored in a column

### retrieveByToken()

```php
public function retrieveByToken($identifier, $token): ?\Illuminate\Contracts\Auth\Authenticatable
```

The user with this identifier and this "remember me" token, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$identifier` | `mixed` |  | the value kept in the cookie |
| `$token` | `string` |  | the token kept in the cookie |

### updateRememberToken()

```php
public function updateRememberToken(\Illuminate\Contracts\Auth\Authenticatable $user, $token): void
```

Writes the "remember me" token of a user, in its column alone.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$user` | `Authenticatable` |  | the user, which receives the token |
| `$token` | `string` |  | the new token |

### retrieveByCredentials()

```php
public function retrieveByCredentials(array $credentials): ?\Illuminate\Contracts\Auth\Authenticatable
```

The user with these values, null when there is none. A null value identifies nobody.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$credentials` | `array<string, mixed>` |  | the values by property, and the password, which is left to validateCredentials() |

**Throws** `InvalidArgumentException`: when a value is a closure

**Throws** `LogicException`: when several users have them

### validateCredentials()

```php
public function validateCredentials(\Illuminate\Contracts\Auth\Authenticatable $user, array $credentials): bool
```

Whether the password is the one of the user.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$user` | `Authenticatable` |  | the user found by its credentials |
| `$credentials` | `array<string, mixed>` |  | the ones given to Auth::attempt(), whose `password` is checked |

### rehashPasswordIfRequired()

```php
public function rehashPasswordIfRequired(\Illuminate\Contracts\Auth\Authenticatable $user, array $credentials, bool $force = false): void
```

Writes the password hashed again when the configuration of the hasher changed, in its column alone.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$user` | `Authenticatable` |  | the user, which receives the hash |
| `$credentials` | `array<string, mixed>` |  | the ones given to Auth::attempt(), with the `password` |
| `$force` | `bool` | `false` | hashes it again in any case |

## Laravel: Unique

```php
final class Eyrie\Bridge\Laravel\Rules\Unique implements \Illuminate\Contracts\Validation\ValidationRule
```

No entity has this value yet: `'email' => ['required', new Unique(User::class, 'email')]`. The message is the one of the
rule `unique` of Laravel. The check reads the rows as the unique key of the database does: without the filters, and with the
deleted ones unless the `#[Unique]` leaves them out. A `#[Unique]` is still needed, as two requests can run it at the same time.

### Constructor

```php
public function __construct(string $class, string $property, ?object $ignore = null, \Eyrie\Database|\Eyrie\Document\DocumentStore|null $db = null)
```

Given to the validator of Laravel, in the rules of an attribute.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string` |  | the entity, or the document |
| `$property` | `string` |  | the property holding the value |
| `$ignore` | `object\|null` | `null` | the entity being updated, which may keep its value, compared by primary key |
| `$db` | `Database\|DocumentStore\|null` | `null` | the database of the request, such as the one of a tenant: the one of the container by default |

## Exists

```php
final class Eyrie\Bridge\Laravel\Rules\Exists implements \Illuminate\Contracts\Validation\ValidationRule
```

An entity has this value: `'category' => ['required', new Exists(Category::class, 'id')]`. The message is the one of the
rule `exists` of Laravel.

### Constructor

```php
public function __construct(string $class, string $property, \Eyrie\Database|\Eyrie\Document\DocumentStore|null $db = null)
```

Given to the validator of Laravel, in the rules of an attribute.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string` |  | the entity, or the document |
| `$property` | `string` |  | the property holding the value |
| `$db` | `Database\|DocumentStore\|null` | `null` | the database of the request, such as the one of a tenant: the one of the container by default |
