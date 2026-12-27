---
title: Documents of MongoDB
description: "Store classes as documents of MongoDB, and query them with the same closures as the entities: embedded objects, lists, references, indexes."
---

Eyrie also stores classes in MongoDB: embedded objects and lists are kept in a single document, and queried with the closures that you already know from the entities.

:::caution[Experimental]
The document mapper appeared in Eyrie 1.3. Its API may change in a minor version, unlike the rest of Eyrie. The changelog lists each change.
:::

It needs MongoDB 8.0 or later, and the [`mongodb` extension][extension] of PHP. The library `mongodb/mongodb` is not needed.

## Connecting

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- A `DocumentStore` is to the documents what a `Database` is to the entities. An application can have both, with the same `cacheDir`.
- In production, set `autoReload: false`, as for a [`Database`](configuration.md#the-database-object).
- An application that uses `mongodb/mongodb` gives its connection: `$client->getManager()`.
- **Transactions need a replica set,** even of one server (`mongod --replSet rs0`): MongoDB only has them there. Writing several documents in one call uses one. MongoDB Atlas always has a replica set.

In a framework, the store is a service: see [Symfony](symfony.md#documents-of-mongodb) and [Laravel](laravel.md#documents-of-mongodb).

## Describing the documents

The examples of this page use these classes:

```php
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;                // _id, given by insert()

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // not stored: loaded by include()

    public function __construct(
        #[Unique]
        public string $email,
        public string $country,
    ) {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $city, public string $country)
    {
    }
}

#[ValueObject]
final readonly class Line
{
    public function __construct(public string $sku, public int $quantity, public int $price)
    {
    }
}

#[Document(collection: 'orders')]
#[Index('createdAt', 'id')]
final class Order
{
    public private(set) ObjectId $id;

    /**
     * @param list<Line>   $lines
     * @param list<string> $tags
     */
    public function __construct(
        #[Index]
        public Customer $customer,                   // another document: its key is stored
        public Address $shipping,                    // embedded
        #[ListOf(Line::class)]
        public array $lines,                         // a list of embedded objects
        #[ListOf('string')]
        public array $tags = [],
        public int $total = 0,
        public ?string $note = null,
        #[StoredAs('created')]
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
    ) {
    }
}
```

The type of a property tells what is stored:

| Property | Stored as |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, backed enum, date | a value |
| a class with `#[ValueObject]` | an embedded object, or a single value when the attribute has `from:` and `to:` |
| a class with `#[Document]` | the key of the document |
| `array` with `#[ListOf]` | a list, whose elements follow the same rules |
| `array` without `#[ListOf]` | free data: stored as it is, and the queries do not look into it |

- **The key** is the property `$id`, or the one with `#[PrimaryKey]`. An `ObjectId` is given by `insert()`. Any other type, such as `int` or a `Uuid`, is given by you.
- **A field has the name of its property.** `#[StoredAs]` gives another one.
- **`null` is not written,** and a missing field is read as `null`. A field missing for a property that cannot be `null` throws a `MappingException` that names the document: let the property accept `null` until an [`update()`](#writing) has filled the old documents.
- **Dates** are stored in UTC, with milliseconds: MongoDB does not keep microseconds.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` and `#[SoftDelete]`](#tenants-soft-delete-and-filters) mean the same as on an entity. The attributes about SQL, such as `#[Column]` or `#[ForeignKey]`, are refused.

## Writing

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // both, or none

$order->note = 'Fragile';
$store->update($order);                   // writes every property

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // writes the total alone

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` never replaces a document: the fields that the class does not know are kept. An embedded object is written as a whole.

Without loading the documents, `update()` and `delete()` of a query change all the matching ones in one command:

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Changing a list

Two requests that load the same document, add an element to its list and save it lose one of the elements: the second one writes the list as it read it. `update()` lets the server change the list, so both elements are there:

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Use it for a list that several requests change. Otherwise, a `#[Version]` on the document makes the second request throw a `StaleEntityException`.

### Transactions

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- When the closure throws, everything is cancelled. MongoDB has no savepoint: an error in a nested transaction cancels the outer one too.
- Two transactions that change the same document do not wait for each other: the second one throws an `Eyrie\Exception\WriteConflictException`. Run it again from its beginning, with documents loaded again.

## Querying

The operators are the ones of a query on entities: `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, the aggregates. See [Writing queries](queries.md).

```php
$store->insert(
    $alan = new Customer('alan@example.com', 'UK'),
    new Order($alan, new Address('London', 'UK'), [new Line('LAMP', 4, 3000), new Line('DESK', 1, 20000)], ['gift'], 32000),
    new Order($alan, new Address('Lyon', 'FR'), [new Line('CABLE', 8, 500)], total: 4000),
);

$found = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === 'CABLE' && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->toList();

$summaries = $store->from(Order::class)
    ->select(fn(Order $o) => ['city' => $o->shipping->city, 'lines' => count($o->lines), 'gift' => in_array('gift', $o->tags, true)])
    ->toList();
```

A list can be read with `array_any()`, `array_all()`, `in_array()`, `count()`, and computed with `array_filter()`, `array_map()` and `array_sum()`:

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` gives the command without running it, as `toSql()` does. A value is always compared as a value: a form that sends `['$ne' => '']` cannot change the query.

### The elements of a list

`elements()` queries the elements themselves, instead of the documents that hold them. The closures that follow can take the document as a second parameter:

```php
$lamps = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->where(fn(Line $l, Order $o) => $l->sku === 'LAMP' && $o->total > 10000)
    ->select(fn(Line $l, Order $o) => ['city' => $o->shipping->city, 'quantity' => $l->quantity])
    ->toList();

$best = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->groupBy(
        fn(Line $l) => $l->sku,
        fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))],
    )
    ->orderByDescending(fn(array $group) => $group['sold'])
    ->take(10)
    ->toList();
```

### What differs from the entities

| | Entities | Documents |
|---|---|---|
| Order of `null` | last | first, as in the indexes of MongoDB |
| `mb_strtolower()` | anywhere | only compared with a text, or in `str_contains()`, `str_starts_with()` and `str_ends_with()`: MongoDB only changes the case of ASCII letters |
| A property of another object | joined | refused for another document: see [below](#references) |
| What has no closure | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | yes | no |

The other [translation rules](translation.md) apply, [null values](translation.md#null-values) included. A closure that cannot be translated throws, and the [PHPStan rule](code-tools.md#phpstan) reports it.

## References

A document refers to another one by its key. `include()` loads it, with one more query for each reference, whatever the number of documents:

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

A reference that is not included only holds its key: reading another property throws. `$store->reference(Customer::class, $id)` creates one without a query.

A condition reads the key of a reference (`$o->customer->id`, `$o->customer === $ada`), and nothing else: MongoDB would join every document before filtering them. Query the other collection first, whose keys are then sent:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

When most queries need it, embed the value in the document, or use the entities. MongoDB has no foreign keys: a reference to a deleted document is loaded as `null`, or throws when the property cannot be `null`.

## Indexes

There are no migrations. `#[Index]` and `#[Unique]` describe the indexes, on a property or on the class for several properties. They can go through embedded objects and lists: `#[Index('lines.sku')]`. Two commands compare them with the database:

| Command | What it does |
|---|---|
| `eyrie:indexes:check` | Lists the indexes that are missing or different, and fails when there are some: run it in CI. The ones that no document declares, such as a text index, are listed without failing. |
| `eyrie:indexes:create` | Creates the missing ones: run it on deployment. |

Eyrie never removes nor replaces an index: the command prints what to run. A unique index on a property that can be `null` leaves out the documents without value, so that several ones can have none.

Without a framework, return them from [`eyrie.php`](migrations.md#without-a-framework), alone or in an array with the migrations, then run `vendor/bin/eyrie indexes:check`:

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** needs an index on the sorted properties followed by the key, such as `#[Index('createdAt', 'id')]` above: the last page is then as fast as the first one.
- **An index of a list** also serves `array_any()`, `in_array()` and `elements()`.
- **A computed condition cannot use an index,** such as `$o->total * 2 > 100`, nor the comparison of two fields. In a condition that has both, the simple part still does.

## Tenants, soft delete and filters

`#[Tenant]`, `#[SoftDelete]` and the filters work [as for the entities](soft-delete-and-tenants.md), with the same methods: `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. One difference: the index of a `#[Unique]` has no `where:`, and also holds the deleted documents.

## Stages of an aggregation

`fromPipeline()` starts from the stages of an [aggregation][aggregation], for what has no closure, such as a search or a graph. Every operator applies to the documents that they return:

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

Never write a value received from a request as a key of a stage: MongoDB would run it as an operator. In a value, wrap it: `['$literal' => $value]`.

## Warming up the cache

The closures are translated once, as the ones of the entities. `cache:warmup` (Symfony) and `eyrie:warm` (Laravel) translate both. Without a framework, call `$store->warm([__DIR__.'/src'])` on deployment: see [Cache and runtimes](runtimes.md#without-a-framework).

## Not available

Joins (`$lookup`), `Decimal128`, validation by the server, change streams, encrypted fields, and text, vector, geographic and expiring indexes. The databases that imitate MongoDB, such as Amazon DocumentDB, are not tested.

See the [API reference](../api/documents.md), and [ADR 0025][adr-0025] for the measures behind these choices.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
