---
title: Getting started
description: Map an entity and write a first query with Eyrie.
---

This page installs Eyrie, maps a class to a table, then queries it.

:::caution
Eyrie is in its 0.x versions: its API may change between two minor versions. Read the changelog before upgrading.
:::

## Requirements

- PHP 8.4.28 or higher on the 8.4 branch, 8.5.13 or higher on the 8.5 branch, or PHP 8.6
- PostgreSQL with the `pdo_pgsql` extension, [MySQL](guides/mysql.md) 8.4 or MariaDB 10.11 with `pdo_mysql`, or [SQLite](guides/sqlite.md) 3.40 with `pdo_sqlite`
- The `mbstring` extension

## Installation

```bash
composer require ostrel-php/eyrie
```

In a Symfony or Laravel application, follow the [Symfony](guides/symfony.md) or [Laravel](guides/laravel.md) guide instead of creating the `Database` object below: the framework creates it for you.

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

## Creating the table

If the table does not exist yet, Eyrie writes it as an SQL migration, from the entity:

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

The [Migrations](guides/migrations.md) guide shows the `eyrie.php` file that these commands read, and how to adopt an existing database.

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
- [Migrations](guides/migrations.md): create and change the tables from the entities.
- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) and [Ostrel](guides/ostrel.md): use Eyrie in your framework.
- [Translation rules](guides/translation.md): what can be written in a closure.
- [Cache and runtimes](guides/runtimes.md): php-fpm, FrankenPHP and worker mode.
