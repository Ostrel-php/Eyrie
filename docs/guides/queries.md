---
title: Writing queries
description: Filter, sort, page, project, group and lock rows with Eyrie.
---

A query starts with `$db->from(Entity::class)` and chains operators. Each operator returns a new query, and leaves the one it was called on unchanged: a query can be kept and reused as a base.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` is the `Eyrie\Database` created in [Getting started](../getting-started.md#creating-the-database-object). `$query->entity()` returns the class that a query reads, such as `User::class`. Every method is listed in the [API reference](../api/query.md).

## The entities of this page

The examples use these entities. The other ones, such as `Product` or `Job`, are plain entities with the properties that the example reads.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relations](relations.md) explains how `$country`, `$user` and `$orders` are mapped.

## When the query runs

Building a query runs no SQL. The operators (`where()`, `orderBy()`, `select()`, `include()`...) only record what the query must do. The SQL runs when a terminal method is called:

| Terminal method | Runs |
|---|---|
| `toList()`, `first()` | A `SELECT` of the results |
| `foreach ($query as $result)` | A `SELECT` read by batches |
| `page()` | A `SELECT` of one page |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | A `SELECT` of one value |
| `delete()`, `update()`, `softDelete()` | A `DELETE` or an `UPDATE` of the matching rows |

The closures are translated to SQL at that moment too: a closure that cannot be translated throws an `Eyrie\Exception\UntranslatableExpression` when the query first runs, not when `where()` is called. `toSql()` translates without running, and PHPStan or `eyrie:lint` report the error before the code runs (see [Translation rules](translation.md#errors)). [Concepts](concepts.md) explains this life cycle.

## Filtering

`where()` takes a closure with one parameter, the entity, returning a condition. Several `where()` are combined with `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

For `OR`, write `||` in one closure. What does not depend on the entity is decided by PHP, which makes a filter optional: without a search, the second line filters nothing.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

When the number of conditions is only known at run time, `array_any()` repeats one for each element of a list with `OR`, and `array_all()` with `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Variables used by the closure are read when the query runs, and sent as SQL parameters: they are never concatenated into the SQL.

What a closure can contain, and the SQL it becomes, is listed in [Translation rules](translation.md).

## Sorting

`orderBy()` sorts in ascending order, `orderByDescending()` in descending order. Each call adds a sort key:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`null` values come last in ascending order and first in descending order, on every database, as on PostgreSQL.

`orderBy()` also takes a `SortDirection`, the enum of PHP 8.6, available on PHP 8.4 and 8.5 through `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Without `orderBy()`, the database returns the rows in any order, which can change from one run to the next.

## Paging

`skip()` and `take()` translate to `OFFSET` and `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` reads a page by cursor: it starts after the last row of the previous page, which the database finds in an index. A page far in the list is as fast as the first one, where `OFFSET` reads every row before it.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // the users of the page
$page->next;     // cursor of the next page, null on the last one
$page->previous; // cursor of the previous page, null on the first one
```

`page()` returns an [`Eyrie\Page`](../api/page.md). The first page takes no cursor, or `null`. The primary key ends the order: two users created at the same time are never on two pages. An index on the sorted columns, then the primary key, serves the query.

`page()` throws:

- an `Eyrie\Exception\InvalidCursorException` when the cursor is malformed, or was built for a query with another order: answer it with a 400 error;
- an `Eyrie\Exception\InvalidArgumentException` when the size is lower than 1;
- an `Eyrie\Exception\LogicException` when the query has `take()`, `skip()` or `distinct()`.

The cursor holds the sorted values of a row, in base64, which anyone can read: do not sort a page by cursor on a value that must stay private.

## Projections

`select()` reads only the columns you need, and builds the result directly, without creating entities.

Into a class, with positional or named arguments:

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Into an array, or a single value:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

A property selected as is keeps its PHP type: a date is a `DateTimeImmutable`, an enum is an enum case. A value that does not depend on the entity, such as a variable, is passed to the result without going through the database. `include()` is ignored with `select()`.

`distinct()` keeps one of the equal results:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Counting and aggregating

These methods run the query and return a single value. They take into account `where()`, `take()` and `skip()`:

| Method | Returns |
|---|---|
| `count()` | The number of rows. After `distinct()`, the number of distinct results |
| `any()`, `any(fn(Order $o) => ...)` | Whether a row matches. The closure is an extra condition, as in `where()` |
| `sum(fn(Order $o) => $o->amount)` | The sum, `0` without rows, as `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | The average as a `float`, or `null` without rows |
| `min(...)`, `max(...)` | The smallest or largest value, or `null` without rows. A property keeps its PHP type, such as a date |

The closure of `sum()`, `average()`, `min()` and `max()` must return a single value. An array or an object throws an `Eyrie\Exception\LogicException`.

## Grouping

`groupBy()` takes the key of the groups, then a closure that turns each group into a result. That closure receives the key and the rows of the group, and aggregates them with the functions of PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` of `array_column()` or `array_map()` | `MIN(...)`, `MAX(...)` |

The result closure keeps its meaning in PHP: given the same groups in memory, it returns the same results.

`groupBy()` throws an `Eyrie\Exception\LogicException` when `orderBy()`, `take()` or `skip()` come before it (they apply to the groups: call them after), or when the query has `distinct()`, `forUpdate()` or `forShare()`.

### Several values in a key

The key closure can return an array. The result closure reads its values from the key:

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

The names are optional: with `[$o->status, $o->amount]`, the status is `$key[0]`. The result returns the values one by one, and not the whole `$key`.

### Filtering and ordering groups

`groupBy()` returns an [`Eyrie\Groups`](../api/groups.md). Its methods apply to the groups, and their closures receive the result of each group:

| Method | Does |
|---|---|
| `where()` | Keeps the groups whose result matches (`HAVING` in SQL) |
| `orderBy()`, `orderByDescending()` | Orders the groups by their result |
| `take()`, `skip()` | Keeps the first groups, or leaves them out |
| `count()` | Runs the query and returns the number of groups |
| `toList()`, `first()` | Runs the query and returns the results, or the first one or `null` |
| `toSql()` | Returns the SQL and its parameters, without running the query |

A `where()` before `groupBy()` filters the rows, a `where()` after it filters the groups:

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

A closure reads the keys of an array, the promoted parameters of a constructor, or the parameter itself for a single value. Without `orderBy()`, and for equal results, the groups are ordered by key.

Dates are grouped by the text of `format()`, in the time zone of PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Other entities

A closure can query an entity that no relation links, with `where()`, then `any()`, `count()`, `sum()`, `average()`, `min()` or `max()`. The list of another query is also read in the same statement:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

These inner queries run inside the SQL of the outer one: `$big->toList()` is not called on its own. In memory, these closures would run one query for each element, with the same result.

## Entities from raw SQL

Some queries have no closure: a recursive query on a tree, a `UNION`, a window function. `fromSql()` takes the `SELECT`, and starts a query on its rows:

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Every operator applies, `include()`, `page()` and the set-based `update()` and `delete()` included. So do the [tenant, the soft delete](soft-delete-and-tenants.md) and the [filters](#filters-for-every-query), which `fetchAll()` does not know.

- **The columns:** the `SELECT` returns the ones of the table of the entity, by their names, as `SELECT *` does. The others are ignored.
- **The parameters** are written `?`, and converted as for [`fetchAll()`](database.md#raw-sql).
- **The order** of the SQL is not kept: use `orderBy()`.
- **The tenant and the filters apply to the rows that the SQL returns,** not to the tables that it reads: a sum computed in the SQL adds the rows of every tenant, unless the SQL has the condition.
- **`forUpdate()` and `forShare()`** throw an `Eyrie\Exception\LogicException`: lock the rows in the SQL.
- The warm-up and PHPStan do not check the SQL.

## Filtering and sorting at run time

A filter or a sort chosen by a client, such as a field name in a query string, is not a closure written in the code. `wherePath()` and `orderByPath()` take the path of a property instead:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

The path is a property name, or several separated by dots to follow many-to-one relations. It is checked against the mapping. The value is always sent as a parameter.

| Operator | Matches the rows where the property |
|---|---|
| `=`, `<>` | Is equal, or not equal, to the value |
| `<`, `<=`, `>`, `>=` | Compares with the value |
| `in` | Is one of the values of a list |
| `startsWith`, `endsWith`, `contains` | Starts with, ends with or contains the text |

`ignoreCase: true` compares in lower case, and only applies to `startsWith`, `endsWith` and `contains`: it is ignored with the other operators. The rules of `null` are the ones of a closure: `wherePath('country.code', '=', null)` becomes `IS NULL`.

- An unknown operator throws an `Eyrie\Exception\InvalidArgumentException` when `wherePath()` is called. Answer it with a 400 error when the operator comes from a client.
- A path that is not a property of the entity, in `wherePath()` or `orderByPath()`, throws an `Eyrie\Exception\MappingException` when the query runs or `toSql()` is called.

Check the paths that a client may use against a list of your own before you pass them: any mapped property can be read otherwise.

## Soft delete and tenants

`#[SoftDelete]` hides the deleted rows, and `#[Tenant]` keeps every query to the rows of one tenant. Both apply to the queries of this page without any call: the rows they hide are left out of the queries, the joins, the subqueries and the collections. [Soft delete and tenants](soft-delete-and-tenants.md) describes their rules for reads and writes, with `withDeleted()`, `onlyDeleted()`, `forTenant()` and `allTenants()`.

## Filters for every query

For other conditions that every query of an entity must have, write a filter: a class that implements `Eyrie\Filter`, whose `condition()` returns the closure of an entity, or `null` for the entities it does not filter.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // without it
```

`filtered()` returns a copy of the database: the one given is unchanged, and the copy shares its connection and its transaction. Create it for each request, from the current user: a filter kept in a shared service would pass to the next request in worker mode. The [Symfony](symfony.md#filtering-by-the-current-user) and [Laravel](laravel.md#filtering-by-the-current-user) guides show where.

The conditions are added to the queries of the entity, their aggregates, pages and groups, the set-based `update()` and `delete()`, and the collections loaded by `include()`. They are not added to:

- `insert()`, `update()`, `delete()` and `upsert()` of entities, which write the objects given;
- `reference()`, `call()` and raw SQL.

The conditions also reach the filtered entities that a query reads through a relation or a subquery:

- **A collection,** in `array_any()`, `array_all()` and `count()`, and a query on [another entity](#other-entities) in a closure: the hidden rows are neither matched nor counted.
- **A nullable relation,** such as `?Customer $customer`: a hidden customer is read as `null`, as a missing one would be. A projection gives `null`, `include()` gives the property `null`, and a condition compares a `null`: `$i->customer?->name === 'Smith'` is false, `$i->customer?->name !== 'Smith'` is true.
- **A relation that cannot be null,** such as `Customer $customer`: the row that reads through it is left out, as an inner join would do. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` returns no name for the invoices of a hidden customer, and `include(fn(Invoice $i) => $i->customer)` leaves these invoices out. `count()`, `any()` and the other methods of the same query leave them out too.

The foreign key itself is a column of the invoice, which hides nothing: `$i->customer->id`, `$i->customer === $customer` and `$i->customer === null` read it, also for a hidden customer.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Give the filter to both entities, as `RegionFilter` does, so that no row refers to a hidden one. The condition of a filter is not filtered itself: when it reads another entity, such as `fn(Customer $c) => $c->country->region === $this->region`, the filters of `Country` are not added to it.

- **Writing an entity with a hidden relation:** `update()` leaves its foreign key unchanged. A copy of the entity needs `track()`: see [below](#updating-a-copy-of-an-entity-with-a-hidden-relation).
- **A query inside a closure** runs in the SQL of the one around it, with its filters: start both from the same copy. An inner query with a filter, or a tenant, that the outer one does not have throws an `Eyrie\Exception\LogicException`.

On PostgreSQL, [row-level security](soft-delete-and-tenants.md#what-is-not-filtered) checks a condition in the database itself, for raw SQL and the other clients too.

A condition that is not a matter of security can also be written once and given to `where()`:

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

### Updating a copy of an entity with a hidden relation

`include()` gives `null` to a nullable relation whose entity is hidden by a filter, or belongs to another tenant. The row still has its foreign key: the `null` only says that you may not see the entity. `update()` and `upsert()` know it, and leave the foreign key unchanged:

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null: the customer is in another region

$invoice->total = 1200;
$db->update($invoice);            // the row keeps its customer_id
```

**A copy loses this knowledge,** which Eyrie attaches to the object returned by the query. A `clone`, or an entity taken back from a session, a cache or a queue, holds a `null` like any other, and `update()` writes it: **the foreign key is erased, without an error**.

Call `track()` on the copy, before you change it. Its `save()` only writes the columns that changed:

```php
$copy = clone $invoice;           // or unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

The other ways are to load the entity again before the change, or not to `include()` the relation: a relation that is not loaded is uninitialized, which a copy keeps, and is never written.

To change the relation, give it another entity. To empty it, read the entity from a database that shows the relation, with `unfiltered()` or `allTenants()`, then write `null`.

## Running a query

| Method | Returns |
|---|---|
| `toList()` | Every result in a `list`, as entities or as the projection |
| `first()` | The first result, or `null`. Runs the query with `LIMIT 1`: use `orderBy()` to choose which one |
| `foreach ($query as $result)` | The results one by one, read by batches of 1,000 |
| `page($size, $cursor)` | One page, as an `Eyrie\Page`: see [Paging](#paging) |
| `count()`, `any()` | The number of rows, or whether one matches |
| `sum()`, `average()`, `min()`, `max()` | One aggregated value: see [Counting and aggregating](#counting-and-aggregating) |
| `delete()` | Deletes the matching rows in one statement, without loading them. Returns the number of rows |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Updates the matching rows in one statement. Returns the number of rows |
| `softDelete()` | Marks the matching rows as deleted: see [Soft delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | The SQL and its parameters, without running the query |

`delete()` and `update()` are described in [Changing many rows at once](writes.md#changing-many-rows-at-once). A query that fails in the database throws a `\PDOException`. [Errors](errors.md) lists the exceptions of Eyrie.

### Reading many rows

`toList()` holds every result in memory. A `foreach` on the query reads them by batches of 1,000, with their relations:

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

How the rows reach PHP depends on the database:

- **PostgreSQL**, in a transaction: a cursor reads the rows by batches, and the server computes them as they are fetched.
- **PostgreSQL**, outside a transaction: the cursor is declared `WITH HOLD`, so the server first computes the whole result and keeps it until the loop ends. Run the loop in a [transaction](writes.md#transactions) to avoid it on a large result.
- **MySQL, MariaDB and SQLite:** the rows are read from the driver one by one, and grouped by batches for the relations. The MySQL driver keeps the whole result in memory: see [MySQL and MariaDB](mysql.md#what-differs-from-postgresql).

### Locking rows

`forUpdate()` locks the rows until the end of the transaction, so that no other one changes them meanwhile. With `skipLocked: true`, the rows that another transaction locked are left out, which lets several workers share a queue:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` locks the rows as well, but shares the lock with the other readers: they can still read and share-lock the rows, and only a change or `forUpdate()` waits. It keeps rows unchanged while the transaction relies on them, such as the stock of the products of an order.

- A locked query that runs outside a transaction (`toList()`, `first()`, `foreach` or `page()`) throws an `Eyrie\Exception\LogicException`: the rows would be unlocked at once.
- `skipLocked: true` and `noWait: true` together throw an `Eyrie\Exception\LogicException`.
- Only the rows of the entity queried are locked, not the rows of the relations read by `include()`. MariaDB is the exception: it also locks the rows of the joined tables.
- On SQLite, the locks have no effect, and `skipLocked` or `noWait` throw: see [SQLite](sqlite.md#what-differs-from-postgresql).

With `noWait: true`, a row that another transaction locked throws an `Eyrie\Exception\LockNotAvailableException` at once, instead of waiting. This exception extends `\PDOException`. PostgreSQL then aborts the transaction, MySQL and MariaDB do not: run the query in a nested transaction, whose savepoint is rolled back, to go on in the same way on all of them:

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // another user is editing this account
    }
    // the transaction goes on
});
```
