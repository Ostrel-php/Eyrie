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

`page()` reads a page by cursor: it starts after the last row of the previous page, which the database finds in an index. A page far in the list is as fast as the first one, where `OFFSET` reads every row before it.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // the users of the page
$page->next;     // cursor of the next page, null on the last one
$page->previous; // cursor of the previous page, null on the first one
```

The first page takes no cursor. The primary key ends the order: two users created at the same time are never on two pages. An index on the sorted columns, then the primary key, serves the query.

A cursor that is malformed, or built for a query with another order, throws an `InvalidCursorException`: answer it with a 400 error. `page()` cannot follow `take()`, `skip()` or `distinct()`.

The cursor holds the sorted values of a row, in base64, which anyone can read: do not sort a page by cursor on a value that must stay private.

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

`distinct()` keeps one of the equal results:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Counting and aggregating

These methods run the query and return a single value. They follow `where()`, `take()` and `skip()`:

| Method | Returns |
|---|---|
| `count()` | The number of rows |
| `any()`, `any(fn(Order $o) => ...)` | Whether a row matches |
| `sum(fn(Order $o) => $o->amount)` | The sum, `0` without rows, as `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | The average as a `float`, or `null` without rows |
| `min(...)`, `max(...)` | The smallest or largest value, or `null` without rows. A property keeps its PHP type, such as a date |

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

### Filtering and ordering groups

After `groupBy()`, the operators apply to the groups: `where()`, `orderBy()`, `take()`, `skip()` and `count()`, whose closures receive the result of each group. A `where()` before `groupBy()` filters the rows.

```php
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

In memory, these closures run one query for each element, with the same result.

## Filtering and sorting at run time

A filter or a sort chosen by a client, such as a field name in a query string, is not a closure written in the code. `wherePath()` and `orderByPath()` take the path of a property instead:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

The path is checked against the mapping, and can follow many-to-one relations. The value is always sent as a parameter. Operators: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` and `contains`.

## Soft delete and tenants

Two attributes hide rows from every query of an entity, in the joins and the subqueries too, and check the writes.

```php
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;                         // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    // ...
}
```

**Soft delete.** The rows whose date of deletion is set are left out of the queries of the entity, the collections loaded by `include()`, and `array_any()`, `array_all()` and `count()` on a collection. An entity reached by a many-to-one relation is still read when it is deleted: the invoice of a deleted customer keeps its customer.

```php
$db->softDelete($invoice);                                   // writes the date, and gives it to the entity
$db->restore($invoice);
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
$db->from(Invoice::class)->withDeleted()->toList();          // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();
```

`delete()` still deletes the row.

**Tenants.** A query or a write on an entity with a `#[Tenant]` needs the tenant of the request, and throws without it:

```php
$db = $db->forTenant($customer);     // an entity, or the value of the column: an id, a Uuid, an enum
$db->from(Invoice::class)->toList(); // WHERE t0."tenant_id" = ?
$db->allTenants();                   // every tenant: administration, commands
```

- The condition is added to the queries of the entity, its collections and subqueries, and to the joins that reach it, also from `orderByPath()` and `wherePath()`.
- `insert()` gives the tenant to an entity whose property is not initialized, and refuses an entity of another tenant.
- `update()`, `delete()` and `softDelete()` of an entity only change a row of the tenant: otherwise they throw a `StaleEntityException`.
- `link()` and `unlink()` refuse an entity or a target of another tenant.
- The key of `upsert()` must contain the tenant property.
- `forTenant()` returns a copy of the database, like `filtered()`: create it for each request.

A `#[Unique]` of the entity should contain the tenant: `eyrie:schema:check` warns about one that does not, since two tenants could not have the same value.

## Filters for every query

For other conditions that every query of an entity must have, write a filter:

```php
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

A query that reads a filtered entity through a relation to one entity, in a condition, a projection, a sort or `include()`, or through `array_any()` on a collection, throws: the condition cannot be added there yet, and the query would return rows that the filter hides. Query the filtered entity itself, or remove the filter with `unfiltered()`. The attributes of [soft delete and tenants](#soft-delete-and-tenants) do not have this limit.

On PostgreSQL, [row-level security][rls] checks a condition in the database itself, for raw SQL and the other clients too.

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

## Running a query

| Method | Returns |
|---|---|
| `toList()` | Every row, as entities or as the projection |
| `first()` | The first row, or `null` |
| `foreach ($query as $result)` | The results one by one, read by batches |
| `toSql()` | The SQL and its parameters, without running the query |

### Reading many rows

`toList()` holds every result in memory. A `foreach` on the query reads them by batches of 1,000, with their relations:

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Locking rows

`forUpdate()` locks the rows until the end of the transaction, so that no other one changes them meanwhile. With `skipLocked: true`, the rows that another transaction locked are left out, which lets several workers share a queue:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` locks the rows as well, but shares the lock with the other readers: they can still read and share-lock the rows, and only a change or `forUpdate()` waits. It keeps rows unchanged while the transaction relies on them, such as the stock of the products of an order.

With `noWait: true`, a row that another transaction locked throws a `LockNotAvailableException` at once, instead of waiting. PostgreSQL then aborts the transaction, MySQL and MariaDB do not: run the query in a nested transaction, whose savepoint is rolled back, to go on in the same way on all of them:

```php
$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // another user is editing this account
    }
    // the transaction goes on
});
```

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
