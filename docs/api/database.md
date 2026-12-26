---
title: "Database"
description: "The entry point: queries, writes, transactions, filters, tenants and raw SQL."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Database` wraps a PDO connection. It starts the queries, writes the entities and runs the transactions. `filtered()`, `forTenant()` and `allTenants()` return copies that share its connection.

## Database

```php
final class Eyrie\Database
```

Entry point. Holds no state tied to an HTTP request: can be created once per worker.

### $pdo

```php
public \PDO $pdo
```

The connection, opened when it is first used: creating a Database does not need the database.

### Constructor

```php
public function __construct(\PDO|\Closure $pdo, string $cacheDir, bool $autoReload = true, ?\Eyrie\QueryLogger $logger = null, ?string $driver = null)
```

Wraps a connection: `new Database(\PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret'), __DIR__.'/var/eyrie')`.
Creating it sends nothing to the database when the connection is a closure. The dialect of SQL is chosen from the driver
of the connection: PostgreSQL, MySQL, MariaDB or SQLite.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$pdo` | `\PDO\|(\Closure(): \PDO)` |  | the connection, or a closure that opens it: the closure is called for the first statement, and again when a worker finds the connection lost (see the guide of the runtimes) |
| `$cacheDir` | `string` |  | the directory of the translated closures, created when missing: one PHP file for each closure, read by opcache. Clear it on deployment, then call warm() |
| `$autoReload` | `bool` | `true` | whether a closure whose file changed is translated again: true in development, false in production, where the files only change with a deployment |
| `$logger` | `QueryLogger\|null` | `null` | receives every statement, its parameters and its duration |
| `$driver` | `string\|null` | `null` | the driver of the connection that the closure opens: `pgsql` (by default), `mysql`, `mariadb` or `sqlite`. With a connection given as is, it is read from the connection, and a different value throws |

**Throws** `InvalidArgumentException`: when the driver is not supported, or differs from the one of the connection

### from()

```php
public function from(string $class, ?string $function = null, array $arguments = []): \Eyrie\Query
```

Starts a query on an entity: `$db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList()`. Nothing is sent
to the database before a method that runs the query, such as toList().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | the entity, a class with #[Entity] |
| `$function` | `string\|null` | `null` | a function of the database that returns rows of the table, read instead of the table: `from(Product::class, 'products_near', [$point])`. PostgreSQL only |
| `$arguments` | `list<mixed>` | `[]` | the arguments of the function, sent as parameters |

**Returns** `Query<T, T>`

**Throws** `LogicException`: when a function is given on another database than PostgreSQL

### fromSql()

```php
public function fromSql(string $class, string $sql, array $params = []): \Eyrie\Query
```

Starts a query on the rows of a SELECT, for what has no closure, such as a recursive query or a window function:
`$db->fromSql(Category::class, 'WITH RECURSIVE tree AS (...) SELECT * FROM tree', [$id])->where(...)->toList()`.
Every operator applies, and so do the tenant, the soft delete and the filters, on the rows that the SQL returns. Its
ORDER BY is not kept: use orderBy().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | the entity whose columns the SQL returns, by their names |
| `$sql` | `string` |  | a SELECT, with `?` for each parameter |
| `$params` | `list<mixed>` | `[]` | the values of the parameters, converted as for fetchAll() |

**Returns** `Query<T, T>`

### filtered()

```php
public function filtered(\Eyrie\Filter ...$filters): self
```

A copy whose queries also match the conditions of the filters, such as the region of the request:
`$db->filtered(new RegionFilter($region))`. The copy shares the connection and its transaction; this database is
unchanged. The conditions are also added to the joins and subqueries that read a filtered entity: include() gives
null to a nullable relation whose entity is hidden. The writes of entities and raw SQL are not filtered.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$filters` | `Filter` |  | each gives the condition of the entities it names |

### unfiltered()

```php
public function unfiltered(string ...$classes): self
```

A copy without the filters of the given classes: `$db->unfiltered(RegionFilter::class)`, for an administration page.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$classes` | `class-string<Filter>` |  | the classes of the filters to remove |

### forTenant()

```php
public function forTenant(object|string|int $tenant): self
```

A copy whose queries and writes of the entities with a #[Tenant] only see the rows of this tenant. The copy shares the
connection and its transaction; this database is unchanged. Without forTenant() or allTenants(), a query or a write of
such an entity throws.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$tenant` | `int\|string\|object` |  | an entity, such as the customer of the request, or the value of the tenant column: an id, a Uuid or a BackedEnum |

**Throws** `InvalidArgumentException`: when the object is neither an entity nor a value stored as an integer or a text

### allTenants()

```php
public function allTenants(): self
```

A copy that reads and writes the rows of every tenant, for administration and commands.

### warm()

```php
public function warm(iterable $paths): array
```

Translates the query closures of the given files or directories into the cache, so that no request translates them.
Run it on deployment, after clearing the cache directory: the Symfony and Laravel commands do it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$paths` | `iterable<string>` |  | the files or directories of the code that holds queries |

**Returns** `array{compiled: int, errors: list<string>}`: the number of closures translated, and the errors of those that cannot be: fail the deployment when there are some

### createTables()

```php
public function createTables(iterable $paths): void
```

Creates the tables, indexes and foreign keys of the entities found in the given files or directories, such as in the
setUp() of a test. A database that keeps its data needs migrations instead.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$paths` | `iterable<string>` |  | the files or directories of the entities |

**Throws** `LogicException`: when no entity is found

**Throws** `\PDOException`: when the database refuses the statement

### insert()

```php
public function insert(object ...$entities): void
```

Inserts the entities, and gives each one its generated primary key and the values computed by the database. An entity
is inserted after the ones it refers to, whatever their order, and the entities of a class are inserted with one
statement. A related entity that is not given is not inserted: insert it first, or give it too.
Several entities are inserted in a transaction: all of them or none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | the entities to insert, of one or several classes |

**Throws** `\PDOException`: when the database refuses a row, such as a duplicate key

### upsert()

```php
public function upsert(\Closure $key, object ...$entities): void
```

Inserts the entities, or updates the row that has the same key: `upsert(fn(Product $p) => $p->sku, ...$products)`.
The key is the primary key or a #[Unique] of their class. Every column that insert() would write is updated, except the
key and the primary key. Each entity gets the primary key and the computed values of its row. The entities are written
in a transaction. With a #[SoftDelete], the row that has the key is restored when it was deleted.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(T): mixed` |  | the property of the key, or an array of them for a composite key |
| `...$entities` | `T` |  | entities of a single class |

**Throws** `LogicException`: when the key is not a unique key of the class, or when the class has a #[Version]; with a #[Tenant], when the key does not contain it; on MySQL and MariaDB, when the class has another unique key

**Throws** `InvalidArgumentException`: when the entities are not of the same class, or two of them have the same key

**Throws** `\PDOException`: when the database refuses the statement

### insertMissing()

```php
public function insertMissing(\Closure $key, object ...$entities): void
```

Inserts the entities whose key is not in the table, and leaves the rows that have it unchanged:
`insertMissing(fn(Product $p) => $p->sku, ...$products)`. Each entity gets the primary key of its row, inserted or not.
The rules of upsert() apply.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(T): mixed` |  | the property of the key, or an array of them for a composite key |
| `...$entities` | `T` |  | entities of a single class |

**Throws** `LogicException`: as upsert(), and when the class has a #[SoftDelete], unless the #[Unique] of the key leaves the deleted rows out

**Throws** `InvalidArgumentException`: as upsert()

**Throws** `\PDOException`: when the database refuses the statement

### update()

```php
public function update(object ...$entities): void
```

Writes every initialized mapped column of the entities, by primary key. Several entities are updated in a transaction.
A row that no longer exists is not an error, unless the entity has a #[Version] or a #[Tenant]: use track() to write
only the columns that changed.

The foreign key of a relation that include() read as null because a filter or the tenant hides its entity is left
unchanged, for the object returned by the query only: a clone or an unserialized copy writes the null, and needs track().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | the entities to update |

**Throws** `StaleEntityException`: when an entity with a #[Version] was changed since it was loaded, or when the row of an entity with a #[Tenant] belongs to another tenant

**Throws** `\PDOException`: when the database refuses the statement

### delete()

```php
public function delete(object ...$entities): void
```

Deletes the entities by primary key, each one before the ones it refers to. Several entities are deleted in a
transaction. On an entity with a #[SoftDelete], the row is deleted too: softDelete() keeps it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | the entities to delete |

**Throws** `StaleEntityException`: when an entity with a #[Version] was changed since it was loaded, or when the row of an entity with a #[Tenant] belongs to another tenant

**Throws** `\PDOException`: when a foreign key refers to a row

### softDelete()

```php
public function softDelete(object ...$entities): void
```

Marks entities with a #[SoftDelete] as deleted now, by primary key, and sets their property: the queries leave them out
from then on. Several entities are written in a transaction.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | the entities to mark as deleted |

**Throws** `LogicException`: when an entity has no #[SoftDelete]

**Throws** `StaleEntityException`: when an entity with a #[Version] was changed since it was loaded

**Throws** `\PDOException`: when the database refuses the statement

### restore()

```php
public function restore(object ...$entities): void
```

Restores entities marked as deleted by softDelete(): their date of deletion becomes null. Several entities are written
in a transaction.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | the entities to restore |

**Throws** `LogicException`: when an entity has no #[SoftDelete]

**Throws** `StaleEntityException`: when an entity with a #[Version] was changed since it was loaded

**Throws** `\PDOException`: when the database refuses the statement

### link()

```php
public function link(object $entity, \Closure $relation, object ...$targets): int
```

Adds entities to a many-to-many relation: `link($user, fn(User $u) => $u->tags, $php, $sql)` inserts the rows of the
link table. A link that exists already is kept, when the table has a primary key or a unique constraint on its two
columns. The property of the entity is not changed. With forTenant(), the entity and the targets must belong to the
tenant.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$entity` | `T` |  | the owner of the relation, inserted before |
| `$relation` | `\Closure(T): mixed` |  | the many-to-many property: `fn(User $u) => $u->tags` |
| `...$targets` | `object` |  | the entities to link, of the class of the relation |

**Returns** `int`: number of added links

**Throws** `LogicException`: when the closure is not a many-to-many relation, or when an entity belongs to another tenant

**Throws** `InvalidArgumentException`: when a target is not of the class of the relation

**Throws** `\PDOException`: when the database refuses the statement

### unlink()

```php
public function unlink(object $entity, \Closure $relation, object ...$targets): int
```

Removes entities from a many-to-many relation: `unlink($user, fn(User $u) => $u->tags, $php)` deletes the rows of the
link table. The entities themselves are not deleted, and the property of the entity is not changed.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$entity` | `T` |  | the owner of the relation |
| `$relation` | `\Closure(T): mixed` |  | the many-to-many property: `fn(User $u) => $u->tags` |
| `...$targets` | `object` |  | the entities to unlink |

**Returns** `int`: number of removed links

**Throws** `LogicException`: as link()

**Throws** `InvalidArgumentException`: when a target is not of the class of the relation

**Throws** `\PDOException`: when the database refuses the statement

### reference()

```php
public function reference(string $class, object|array|string|int $id): object
```

An entity of which only the primary key is known, without a query: to write or compare a relation, such as
`new Order($db->reference(Customer::class, 5))`, or to delete it. Reading another property throws a LogicException. A
composite key is given by property: `reference(OrderLine::class, ['order' => 42, 'product' => 7])`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | the entity |
| `$id` | `int\|string\|object\|array<string, mixed>` |  | the value of the primary key, by property for a composite key |

**Returns** `T`

**Throws** `InvalidArgumentException`: when a value of the key is missing, or a composite key is given as a single value

### track()

```php
public function track(object ...$entities): \Eyrie\Tracker
```

Takes a snapshot of the entities: save() on the result writes the columns changed since, and only them.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | entities loaded or inserted before |

### call()

```php
public function call(string $procedure, mixed ...$arguments): array
```

Calls a stored procedure: `call('close_month', 2026, 3)`, or with the names of its parameters
`call('close_month', year: 2026)`. PostgreSQL, MySQL and MariaDB.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$procedure` | `string` |  | its name, possibly with its schema |
| `...$arguments` | `mixed` |  | its IN and INOUT parameters, by position or by name |

**Returns** `array<string, mixed>`: its OUT and INOUT parameters by name, as the database returns them; empty without any

**Throws** `InvalidArgumentException`: when the name is not a valid identifier

**Throws** `LogicException`: on SQLite, which has no stored code

**Throws** `\PDOException`: when the procedure fails

### transaction()

```php
public function transaction(\Closure $work): mixed
```

Runs the closure in a transaction: committed when it returns, rolled back when it throws, and the exception is thrown
again. A nested call uses a savepoint, rolled back alone. Use it rather than PDO::beginTransaction(), which Eyrie does
not see. When MySQL or MariaDB cancel the transaction after a deadlock, it throws a TransactionCancelledException:
run the whole closure again.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$work` | `\Closure(self): T` |  | receives this database |

**Returns** `T`: the return value of the closure

### fetchAll()

```php
public function fetchAll(string $sql, array $params): array
```

Runs raw SQL and returns all its rows: `fetchAll('SELECT id, name FROM users WHERE age > ?', [18])`. Each row is a
list of its column values, in the order of the SELECT, as PDO returns them. Filters and tenants are not applied.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$sql` | `string` |  | the statement, with `?` for each parameter |
| `$params` | `list<mixed>` |  | the values of the parameters: scalars and null, an enum (its value), a value object (its stored value), or a date, sent as an instant with its time zone on PostgreSQL and in UTC on MySQL, MariaDB and SQLite: format it yourself for a DATE or zoneless column |

**Returns** `list<list<int|float|string|bool|null>>`

### iterate()

```php
public function iterate(string $sql, array $params): \Generator
```

Runs raw SQL and returns its rows one by one, as fetchAll() does. PHP does not copy them into an array, but PostgreSQL
sends the whole result to PDO before the first row: a foreach on a query reads large results by batches instead.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$sql` | `string` |  | the statement, with `?` for each parameter |
| `$params` | `list<mixed>` |  | the values of the parameters, converted as for fetchAll() |

**Returns** `\Generator<int, list<int|float|string|bool|null>>`

### execute()

```php
public function execute(string $sql, array $params): int
```

Runs a raw statement that returns no rows: `execute('UPDATE users SET active = ? WHERE id = ?', [false, 7])`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$sql` | `string` |  | the statement, with `?` for each parameter |
| `$params` | `list<mixed>` |  | the values of the parameters, converted as for fetchAll() |

**Returns** `int`: number of affected rows; MySQL and MariaDB count the changed rows only, unless the connection was opened with ATTR_FOUND_ROWS, as the bridges do
