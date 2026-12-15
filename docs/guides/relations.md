---
title: Relations
description: Map relations between entities, navigate them in queries and load them.
---

Eyrie maps many-to-one and one-to-many relations. Queries navigate them with plain PHP, and `include()` loads them.

## Mapping relations

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\OneToMany;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[OneToMany(Order::class, mappedBy: 'user')]
    public array $orders;
}
```

- **Many-to-one:** a property typed with an entity. Its column is the property name in snake case followed by `_id`: `user_id`, `country_id`. `#[ManyToOne(column: 'owner_id')]` sets another column. A nullable type, such as `?Country`, maps a nullable column.
- **One-to-many:** an `array` property with `#[OneToMany]`, which names the entity of the collection and its many-to-one property pointing back.
- **Primary key:** the `id` property, or the property marked with `#[Id]`.

## Navigating in queries

A closure follows a many-to-one relation with `->` or `?->`. Eyrie adds a `LEFT JOIN` for each relation of the path:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Several closures navigating the same relation share one join. `$u->country === null` compares the column `country_id`.

A collection is read with the array functions of PHP:

| PHP | Meaning | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | At least one order matches | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Every order matches, or there is none | `NOT EXISTS (...)` |
| `count($u->orders)` | Number of orders | `(SELECT COUNT(*) ...)` |

The closure given to `array_any()` and `array_all()` can read the entities around it:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Relations can be used in `orderBy()` and `select()` too:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

## Loading relations

Eyrie never loads a relation by itself. A relation that is not loaded stays uninitialized, and reading it throws an `Error`: a hidden query per entity (the "N+1" problem) cannot happen.

`include()` loads relations with the entities:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

A collection is loaded by a second query, `WHERE user_id = ANY(...)`, ordered by primary key, whatever the number of users. A missing many-to-one relation is `null`.

`include()` is ignored by `select()`, which only reads the columns it needs.

## Current limits

- Many-to-many and one-to-one relations, and composite keys, are not supported yet.
- `include()` cannot go through a collection yet, such as the product of each order of a user.
- A related entity shared by several rows is a different object in each row.
