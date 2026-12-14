---
title: Writing queries
description: Filter, sort, page and project with Eyrie.
---

A query starts with `$db->from(Entity::class)` and chains operators. Each operator returns a new query: a query can be kept and reused as a base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtering

`where()` takes a closure with one parameter, the entity, returning a condition. Several `where()` are combined with `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Variables used by the closure are read when the query runs, and sent as SQL parameters: they are never concatenated into the SQL.

## Sorting

`orderBy()` sorts in ascending order, `orderByDescending()` in descending order. Each call adds a sort key:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` also takes a `SortDirection`, the enum of PHP 8.6, available on PHP 8.4 and 8.5 through `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paging

`skip()` and `take()` translate to `OFFSET` and `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

## Projections

`select()` reads only the columns you need, and builds the result directly, without creating entities.

Into a class, with positional or named arguments:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Into an array, or a single value:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

A property selected as is keeps its PHP type: a date is a `DateTimeImmutable`, an enum is an enum case. A value that does not depend on the entity, such as a variable, is passed to the result without going through the database.

## Running a query

| Method | Returns |
|---|---|
| `toList()` | Every row, as entities or as the projection |
| `first()` | The first row, or `null` |
| `toSql()` | The SQL and its parameters, without running the query |
