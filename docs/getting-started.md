---
title: Getting started
description: Map an entity and write a first query with Eyrie.
---

This page maps a class to a table, then queries it.

:::caution
Eyrie is a technical spike: it is not published on Packagist yet, and every API may change.
:::

## Requirements

- PHP 8.4.28 or higher on the 8.4 branch, 8.5.13 or higher on the 8.5 branch, or PHP 8.6
- The `pdo` extension, with PostgreSQL (other databases will follow)

## Mapping an entity

An entity is a class with the `#[Entity]` attribute. Every non-static property is mapped, to a column named in snake case: `createdAt` is read from `created_at`.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Without `table`, the table name is the class name in snake case.
- `#[Column(name: ...)]` sets the name of a column that does not follow the convention.
- Supported types: `int`, `float`, `bool`, `string`, `DateTimeImmutable` and backed enums. A nullable type maps a nullable column.

Entities are created without calling their constructor, so readonly and private properties are supported.

## Creating the database object

`Database` takes a PDO connection and a cache directory, where the translated queries are stored:

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` keeps no state tied to a request: create it once, including in worker mode.

## A first query

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` returns `User` objects. The closure is never called: Eyrie reads its code and translates it to SQL.

To see the generated SQL without running it, call `toSql()`:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Next steps

- [Writing queries](guides/queries.md): filters, sorting, paging and projections.
- [Relations](guides/relations.md): map, navigate and load relations.
- [Writing data](guides/writes.md): insert, update, delete and transactions.
- [Translation rules](guides/translation.md): what can be written in a closure.
- [Cache and runtimes](guides/runtimes.md): php-fpm, FrankenPHP and worker mode.
