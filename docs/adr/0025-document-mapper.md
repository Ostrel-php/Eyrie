# ADR 0025: Document mapper for MongoDB

- **Status:** Proposed
- **Date:** 2026-12-16
- **Version:** 0.12.0

## Context

[ADR 0001](0001-positioning.md) kept the expression tree independent of SQL, so that a document mapper (ODM) could reuse it. This one checks that promise, and decides what the ODM is.

In PHP, a query of MongoDB is an array of operators, or a builder that takes the names of the fields as strings. In .NET, the official driver translates LINQ.

A prototype of 130 lines translates the tree of a closure to MongoDB. 56 conditions were compared with `array_filter()` on 600 documents, as the tests of the ORM do: null and missing fields, embedded objects, lists, nested `array_any()`, computations, dates. **55 give the result of PHP, without any change in the parser nor in the tree.** The other one is `mb_strtolower()` ([below](#texts)). The results are the same on MongoDB 8.0 and 9.0, its two last major versions, with PHP 8.4, 8.5 and 8.6. The durations below are the ones of MongoDB 9.0, on 300,000 orders.

## Decision

```php
#[Document(collection: 'orders')]
final class Order
{
    public ObjectId $id;                        // _id, given by insert()
    #[Index]
    public Customer $customer;                  // another document: its key is stored
    public Address $shipping;                   // #[ValueObject]: embedded
    /** @var list<Line> */
    #[ListOf(Line::class)]
    public array $lines;                        // a list of embedded objects
    /** @var list<string> */
    #[ListOf('string')]
    public array $tags;
    public ?string $note;
    public DateTimeImmutable $createdAt;
}

$orders = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === $sku && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->take(20)
    ->toList();
```

### In the package of the ORM, experimental

The ODM lives in `Eyrie\Document`, in `ostrel-php/eyrie`. A package of its own would depend on the parser, the compiler and the converters, which are `@internal`: they would have to become a public API, or both packages to be released together.

It is marked experimental: its API may change in a minor version, even after the 1.0.0 of the ORM. It only needs `ext-mongodb`, a suggestion like the PDO drivers. The library `mongodb/mongodb` is not needed, and an application that has it gives its connection: `$client->getManager()`.

`DocumentStore` and `DocumentQuery` are the counterparts of `Database` and `Query`, with the same operators. They do not extend them: half of the methods of `Database` are about SQL.

### Mapping

1. **`#[Document]` instead of `#[Entity]`:** the cache warm-up and the PHPStan rule read the class of the parameter of a closure, which then tells the language to translate it to.
2. **The type of a property tells what is stored.** A class with `#[ValueObject]` is embedded, or converted to a single value, as in the ORM. A class with `#[Document]` is stored as its key. `#[ListOf]` gives the type of the elements of a list, with the same rule.
3. **The fields have the names of the properties.** `#[StoredAs('created')]` gives another one. `#[PrimaryKey]`, `#[Version]`, `#[Index]`, `#[Unique]`, `#[NotMapped]` and `#[ReferencedBy]` keep their meaning.
4. **The key** is an `ObjectId`, given by `insert()`, or a value given by PHP: an integer, a text, a `Uuid`. A `string` property stays a text: it is never turned into an `ObjectId`.
5. **A null is not written**, and a missing field is read as null: the query language of MongoDB does not tell them apart either. A unique index can then leave out the documents without value (`sparse`): with a null, the second one is refused.
6. **A field missing for a property that cannot be null** throws, with the key of the document. A default value would be a lie: the queries would not find it. The property accepts null until a set-based `update()` has filled the old documents.
7. **A list is written with consecutive keys.** After an `array_filter()`, a PHP array has holes: MongoDB stores it as an object, in which `in_array()` finds nothing, without an error. An `array` without `#[ListOf]` holds free data, stored as it is: the queries do not look into it.
8. **Dates** are stored in UTC, with milliseconds: MongoDB has no microseconds. They are read in the time zone of PHP, as in the ORM.

### Two languages

MongoDB has two languages for a condition. The one of `find()` uses the indexes, but only compares a field with a value. The expressions (`$expr`) compute and compare fields, but do not use the index of a list, nor any index with the precaution that null needs there. Each side of `&&`, `||` and `!` is translated to the first one when it can, and to the second one otherwise.

| | With the index | With `$expr` |
|---|---|---|
| `$o->total > 500 && $o->total < 600` | 1 ms | 101 ms |
| `str_starts_with($c->email, 'u2999')` | 1 ms | 116 ms |
| `in_array('t7', $o->tags, true)` | 1 ms | 127 ms |
| `array_any($o->lines, fn(Line $l) => $l->sku === 'S7' && $l->quantity > 50)` | 2 ms | 408 ms |

A condition such as `array_any($o->lines, fn(Line $l) => $l->sku === 'S7' && $l->quantity > $l->minimum)` needs `$expr`. Its first part is also sent alone: the index finds the 161 orders that may match, and `$expr` checks them. 401 ms become less than 1.

### The meaning of PHP

| | MongoDB alone | Eyrie |
|---|---|---|
| `$u->name === $value`, with `['$ne' => '']` received from a form | every document: **the value is read as an operator** | the value is always compared as a value (`$eq`) |
| The same in `$expr` or `update()`, with the text `'$password'` | the content of the field `password` | `$literal` |
| `$u->age < 40` in `$expr`, without age | true: null is smaller than everything | false, as in the ORM ([ADR 0006](0006-null-semantics.md)) |
| `$u->age > 5` in `$expr`, with a text in the document | true: a text is greater than any number | the same: Eyrie only writes the type of the property, but another application may write something else |
| A product A, and more than 5 of it | `lines.sku` and `lines.quantity` can match two different lines | `$elemMatch`: the same line |
| The sum of prices stored as texts | 0 | refused when the closure is translated |

**The order** is the one of MongoDB: the documents without value come first. An index gives it: 0.2 ms for the first 20 orders, against 194 when the null values are moved to the end, as the ORM does.

### Texts

Texts are compared exactly, accents and case included, which is the default of MongoDB. `$toLower` only knows ASCII: it is the translation of `strtolower()`, which does the same in PHP. `mb_strtolower()` is translated when it is compared with a value or searched (`===`, `str_contains()`, `str_starts_with()`, `str_ends_with()`), with a regular expression that ignores the case, accents included. Elsewhere it is refused.

### References

1. `include(fn(Order $o) => $o->customer)` runs a second query, with all the keys: 3.3 ms for 1,000 orders, against 6.1 with `$lookup`. `#[ReferencedBy]` and lists of references are loaded in the same way. There is no lazy loading.
2. MongoDB has no foreign keys. A reference to a document that no longer exists is loaded as null, or throws when the property cannot be null.
3. `$o->customer->id` and `$o->customer === $customer` read the key stored in the order.
4. **A condition on another property of a reference is refused**, with the query to write instead:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');
$store->from(Order::class)->where(fn(Order $o) => in_array($o->customer, $french->toList(), true));
```

Only the keys of `$french` are read, then sent. For 300 customers and their 2,923 orders, it takes 4.6 ms, where the `$lookup` that the direct condition needs takes 1.3 seconds: it joins every order before it filters them. A data model that needs this everywhere should embed the country, or use the ORM.

### Writes

1. `insert()`, `update()`, `delete()`, `track()`, and the set-based `update()` and `delete()` are the ones of the ORM.
2. `update()` writes the fields of the class, and never replaces the document: the fields that the class does not know are kept.
3. `#[Version]` is part of the filter: `StaleEntityException` when no document matches.
4. **Several documents given to `insert()` are all inserted or none**, as in the ORM. MongoDB alone keeps the ones before the error: they are inserted in a transaction, 5.0 ms instead of 3.9 for 1,000 documents.
5. `transaction()` gives its session to every query of the store: none can be left out of it by mistake. MongoDB has no savepoint: when a nested call fails, the whole transaction is cancelled, and the next statements are refused until it ends, as after a deadlock on MySQL.
6. Two transactions that change the same document do not wait for each other: the second one fails at once, and the exception tells that it can be run again. Eyrie does not do it alone, as on the other databases: the objects keep what the first run changed, such as their version. A single document is always written atomically, and rarely needs a transaction.

**Transactions need a replica set**, even of one server: `mongod --replSet rs0`. MongoDB Atlas always has one. Without it, `transaction()` and the `insert()` of several documents throw, and tell how to start the server.

### Indexes

There are no tables to create, and no migrations. `eyrie:indexes:check` lists the indexes that are missing, different or not declared, for CI. `eyrie:indexes:create` creates the missing ones. An index is never removed nor replaced by Eyrie: the command prints what to run.

### Connection

`new DocumentStore($manager, database: 'shop', cacheDir: ...)`, or `eyrie.documents: '%env(MONGODB_URL)%'` in Symfony and its equivalent in Laravel. The extension keeps its connections from one HTTP request to the next, and opens them again when the server restarts: both were checked, and nothing has to be written for them. The version of the server and its replica set are known from the connection, without a round trip.

MongoDB before 8.0 is refused. The databases that imitate MongoDB, such as Amazon DocumentDB or FerretDB, are not tested.

### What changes in the existing code

Everything below is `@internal`: the public API of the ORM does not change.

1. `LambdaCompiler` asks a `Dialect` for a SQL translator: it asks an interface instead, with one implementation for SQL and one for MongoDB. The cached translation of a closure is an array in both cases.
2. The parser tells `strtolower()` from `mb_strtolower()`.
3. `Warmer` and the PHPStan rule accept `#[Document]` and `DocumentQuery`.

### Not in this version

In the next one, as both need new syntax in the closures:

- Change a list without loading it: `update(fn(Article $a) => ['tags' => [...$a->tags, 'new']])`.
- Query the elements of the lists, such as the best sellers among the lines of the orders: 410 ms on 300,000 orders. The ORM has a table for them, the ODM has no other way than loading the orders.

Later, if an application needs them: pagination and filters of Ostrel, `Decimal128`, validation of the documents by the server, expiring, text and geographic indexes, change streams, a Rector rule for the documents of Doctrine. `forUpdate()`, `link()` and `call()` have no equivalent.

## Consequences

- The principles of [ADR 0001](0001-positioning.md) hold on a database without SQL: plain PHP, explicit failures, the results of PHP.
- The integration tests compare each condition with `array_filter()`, on MongoDB 8.0 and 9.0, as on the four other databases.
- An application without MongoDB gets no dependency and no service. The speed of the ORM is measured before and after, as for MySQL.
- `Eyrie\Document` has its own query, persister and hydrator, as theirs are written around SQL. The parser, the tree, the cache, the converters and the attributes are shared.
- A class is either an entity or a document. Its value objects can be used by both.
