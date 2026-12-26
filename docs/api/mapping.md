---
title: "Mapping attributes"
description: "Every attribute of the mapping, with its options."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

The attributes are in the namespace `Eyrie\Mapping`. A mapping that breaks a rule throws a `MappingException` the first time that its entity is used, and the PHPStan rule reports it before.

## Entity

```php
attribute Eyrie\Mapping\Entity
```

**Applies to:** a class

### Options

```php
public function __construct(?string $table = null, ?string $comment = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$table` | `string\|null` | `null` | the table, by default the name of the class in snake case: `OrderLine` gives `order_line` |
| `$comment` | `string\|null` | `null` | a comment written on the table by the migrations, except on SQLite, which has none |

## Column

```php
attribute Eyrie\Mapping\Column
```

Optional: every non-static property is mapped by convention (snake_case name). The type and the default are only
used by the migrations, when the PHP type does not say enough: `#[Column(type: 'NUMERIC(10, 2)', default: '0')]`.

**Applies to:** a property

### Options

```php
public function __construct(?string $name = null, ?string $type = null, ?string $default = null, ?string $comment = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$name` | `string\|null` | `null` | the name of the column, by default the name of the property in snake case |
| `$type` | `string\|null` | `null` | the type of the column in the database, such as `VARCHAR(100)` or `NUMERIC(10, 2)` |
| `$default` | `string\|null` | `null` | an SQL expression, such as `now()` or `'0'`, used by the migrations |
| `$comment` | `string\|null` | `null` | a comment written on the column by the migrations, except on SQLite, which has none |

## PrimaryKey

```php
attribute Eyrie\Mapping\PrimaryKey
```

Marks the primary key, when it is not the `id` property. Several properties make a composite key, and a property typed
with an entity can be one of them: `#[PrimaryKey] public Order $order`.

**Applies to:** a property

## Generated

```php
attribute Eyrie\Mapping\Generated
```

A value computed by the database, by a trigger or from the other columns of the row: it is never written, and read back
after each insert and update. With an SQL expression, such as `#[Generated('unit_price * quantity')]`, the migrations
create the column that computes it.

**Applies to:** a property

### Options

```php
public function __construct(?string $expression = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$expression` | `string\|null` | `null` | the SQL that computes the value from the other columns, null when a trigger or a default of the database sets it |

## NotMapped

```php
attribute Eyrie\Mapping\NotMapped
```

A property without a column, such as a password before it is hashed: it is neither read nor written. An entity read from
the database has its default value.

**Applies to:** a property

## Version

```php
attribute Eyrie\Mapping\Version
```

An `int` property counting the writes of an entity: updating or deleting an entity that was changed since it was
loaded throws a StaleEntityException, instead of overwriting the change.

**Applies to:** a property

## SoftDelete

```php
attribute Eyrie\Mapping\SoftDelete
```

A nullable `DateTimeImmutable` property telling when the row was deleted: the deleted rows are left out of the queries,
the collections and the subqueries of the entity. `Database::softDelete()` writes it, `Query::withDeleted()` reads them.

**Applies to:** a property

## Tenant

```php
attribute Eyrie\Mapping\Tenant
```

The property holding the tenant of a row, a column or a many-to-one relation: the queries and the writes of the entity
only see the rows of `Database::forTenant()`, and throw without a tenant, unless `Database::allTenants()` is used.

**Applies to:** a property

## ForeignKey

```php
attribute Eyrie\Mapping\ForeignKey
```

Optional: a property typed with an entity holds a foreign key by convention, in the column named after
the property in snake case followed by `_id`. When the primary key of the entity has several columns, each one is named
after the property and the column of the key.

**Applies to:** a property

### Options

```php
public function __construct(array|string|null $column = null, ?string $comment = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$column` | `string\|array<string, string>\|null` | `null` | the name of the column, or of each one by property of the primary key: `['order' => 'order_id', 'product' => 'product_id']` |
| `$comment` | `string\|null` | `null` | a comment written on the column by the migrations, except on SQLite, which has none |

## ReferencedBy

```php
attribute Eyrie\Mapping\ReferencedBy
```

The entities whose property `$property` refers to this one, through the foreign key of their table. The type of the
property tells how many there are: an array for a collection, a nullable entity for one at most.

**Applies to:** a property

### Options

```php
public function __construct(string $entity, string $property, array $orderBy = [], ?string $indexBy = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$entity` | `class-string` |  | the entity that holds the foreign key |
| `$property` | `string` |  | its property that refers to this entity |
| `$orderBy` | `array<string, \SortDirection>` | `[]` | the order of a collection: properties of the entity, with their direction, such as `['position' => \SortDirection::Ascending]`. The primary key follows |
| `$indexBy` | `string\|null` | `null` | the property of the entity whose values are the keys of a collection: an int, a string or a backed enum, which cannot be null |

## LinkedBy

```php
attribute Eyrie\Mapping\LinkedBy
```

A collection of entities linked by a table holding both primary keys. By default, its columns are the class names
in snake case followed by `_id`.

**Applies to:** a property

### Options

```php
public function __construct(string $entity, string $table, ?string $column = null, ?string $targetColumn = null, array $orderBy = [], ?string $indexBy = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$entity` | `class-string` |  | the other entity |
| `$table` | `string` |  | the link table |
| `$column` | `string\|null` | `null` | its column holding the primary key of this entity |
| `$targetColumn` | `string\|null` | `null` | its column holding the primary key of the other entity |
| `$orderBy` | `array<string, \SortDirection>` | `[]` | the order of the collection: properties of the other entity, with their direction. The primary key follows |
| `$indexBy` | `string\|null` | `null` | the property of the other entity whose values are the keys of the collection: an int, a string or a backed enum, which cannot be null |

## Index

```php
attribute Eyrie\Mapping\Index
```

An index created by the migrations: on a property, or on an entity with the names of several properties.

`#[Index('name', 'price', where: 'active')]` is partial, `#[Index(using: 'gin')]` has another method than `btree`, and
`#[Index(expression: 'lower(email)')]` is set on the entity.

**Applies to:** a class, a property, repeatable

### Options

```php
public function __construct(string ...$properties)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$properties` | `string` |  | the names of the properties, on an entity, then the options by name: `where` (an SQL condition: only the matching rows are indexed), `using` (the method, such as `gin`, on PostgreSQL) and `expression` (SQL to index instead of properties, such as `lower(email)`) |

**Throws** `MappingException`: when an option is unknown, or both properties and an expression are given

## Unique

```php
attribute Eyrie\Mapping\Unique
```

A unique constraint created by the migrations: on a property, or on an entity with the names of several properties.

With an option, it is a unique index: `#[Unique('email', where: 'deleted_at IS NULL')]`,
`#[Unique(expression: 'lower(email)')]`.

**Applies to:** a class, a property, repeatable

### Options

```php
public function __construct(string ...$properties)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$properties` | `string` |  | the names of the properties, on an entity, then the options by name: `where` (an SQL condition: only the matching rows are indexed), `using` (the method, such as `gin`, on PostgreSQL) and `expression` (SQL to index instead of properties, such as `lower(email)`) |

**Throws** `MappingException`: when an option is unknown, or both properties and an expression are given

## Check

```php
attribute Eyrie\Mapping\Check
```

A condition that the database checks on each row that it writes, such as `#[Check('price >= 0')]`, on a property or on the
class. The generated migrations create it, and drop it when it is no longer declared. Its name starts with the table and the
expression, which the error of the database gives.

**Applies to:** a class, a property, repeatable

### Options

```php
public function __construct(string $expression)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$expression` | `string` |  | the SQL condition on the columns of the row. A row where it is null is accepted, as in SQL |

## ValueObject

```php
attribute Eyrie\Mapping\ValueObject
```

How an object is stored. Without argument, each of its properties has its own column: `#[ValueObject]` on an amount with
its currency, or on an address. With them, it is converted to a single value: `#[ValueObject(from: 'fromCents', to: 'cents')]`.
It is set on the class of the object, or on a property when the class belongs to a library. A class with `fromString()` and
`__toString()` needs nothing to be stored in one column.

**Applies to:** a class, a property

### Options

```php
public function __construct(?string $from = null, ?string $to = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$from` | `string\|null` | `null` | creates the object from the value of the column: a static method (`fromString` when only $to is given), `__construct`, or `Class::method` |
| `$to` | `string\|null` | `null` | gives the value to store: a method or a property (`__toString` when only $from is given) |

## Trigger

```php
attribute Eyrie\Mapping\Trigger
```

A trigger of the table of an entity, created by the migrations: `#[Trigger(before: ['insert', 'update'], function: 'set_total')]`.
Its function is written in SQL, in the directory of the functions.

**Applies to:** a class, repeatable

### Options

```php
public function __construct(string $function, array $before = [], array $after = [], ?string $name = null, ?string $when = null, string $each = 'row')
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$function` | `string` |  | the function that it runs, without parentheses |
| `$before` | `list<string>` | `[]` | `insert`, `update`, `delete` or `truncate`: one of $before and $after is given |
| `$after` | `list<string>` | `[]` | the same events, for a trigger that runs after them |
| `$name` | `string\|null` | `null` | by default, the name of the function |
| `$when` | `string\|null` | `null` | an SQL condition, such as `NEW.price <> OLD.price` |
| `$each` | `string` | `'row'` | `row`, or `statement` |

**Throws** `MappingException`: when the events, the name of the function or $each are invalid

## SqlFunction

```php
attribute Eyrie\Mapping\SqlFunction
```

A PHP function or static method that stands for a function of the database in queries: its signature gives the types.
A query never calls it: its body can do the same computation in PHP, or throw.

`#[SqlFunction('similarity')]`, or any SQL with the arguments by position: `#[SqlFunction(expression: '{0} ILIKE {1}')]`.

**Applies to:** a method

### Options

```php
public function __construct(?string $name = null, ?string $expression = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$name` | `string\|null` | `null` | the name of the function of the database, called with the arguments in order |
| `$expression` | `string\|null` | `null` | any SQL, with `{0}`, `{1}`... for the arguments: given instead of $name |

**Throws** `InvalidArgumentException`: when both or neither are given
