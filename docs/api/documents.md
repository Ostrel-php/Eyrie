---
title: "Documents"
description: "The document mapper for MongoDB, experimental: the store, its queries, and the mapping attributes."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

Everything on this page is experimental: it may change in a minor version. The guide [Documents of MongoDB](../guides/documents.md) shows how to use these classes together. The attributes of `Eyrie\Mapping` that the documents share with the entities are in the [mapping reference](mapping.md).

## DocumentStore

```php
final class Eyrie\Document\DocumentStore
```

Entry point of the document mapper, for MongoDB 8.0 or later. Holds no state tied to an HTTP request: can be created once
per worker.

### Constructor

```php
public function __construct(\MongoDB\Driver\Manager $manager, string $database, string $cacheDir, bool $autoReload = true, ?\Eyrie\QueryLogger $logger = null)
```

Reads and writes the documents of a database:
`new DocumentStore(new Manager('mongodb://mongo:27017/?replicaSet=rs0'), 'shop', __DIR__.'/var/eyrie')`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$manager` | `Manager` |  | the connection of the extension: `$client->getManager()` with the library `mongodb/mongodb` |
| `$database` | `string` |  | the name of the database |
| `$cacheDir` | `string` |  | the directory of the translated closures, which can be the one of a Database |
| `$autoReload` | `bool` | `true` | whether a closure whose file changed is translated again: true in development, false in production, where the files only change with a deployment |
| `$logger` | `QueryLogger\|null` | `null` | receives every command as JSON, with its duration |

### from()

```php
public function from(string $class): \Eyrie\Document\DocumentQuery
```

Starts a query on the documents of a class: `$store->from(Order::class)->where(fn(Order $o) => $o->total > 500)->toList()`.
Nothing is sent before a method that runs the query, such as toList().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | a class with #[Document] |

**Returns** `DocumentQuery<T, T>`

### fromPipeline()

```php
public function fromPipeline(string $class, array $pipeline): \Eyrie\Document\DocumentQuery
```

Starts a query on the documents that the stages of an aggregation return, for what has no closure, such as a search
index or `$graphLookup`: `$store->fromPipeline(Order::class, [['$search' => [...]]])->where(...)->toList()`.
Every operator applies, and so do the tenant, the soft delete and the filters, on the documents that the stages return.
The dates and the enums of PHP are converted. Never write a value received from a request as a key of a stage: MongoDB
would run it as an operator.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | the class whose fields the stages return |
| `$pipeline` | `list<array<string, mixed>>` |  | the stages, as MongoDB documents them |

**Returns** `DocumentQuery<T, T>`

### filtered()

```php
public function filtered(\Eyrie\Filter ...$filters): self
```

A copy whose queries also match the conditions of the filters, such as the region of the request:
`$store->filtered(new RegionFilter($region))`. The copy shares the connection and its transaction; this store is
unchanged. The conditions are also added to the queries of include(): a nullable reference to a hidden document is
null, and it is left out of a list. They apply to the set-based update() and delete(), not to the writes of given
documents.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$filters` | `Filter` |  | each gives the condition of the documents it names |

### unfiltered()

```php
public function unfiltered(string ...$classes): self
```

A copy without the filters of the given classes: `$store->unfiltered(RegionFilter::class)`, for an administration page.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$classes` | `class-string<Filter>` |  | the classes of the filters to remove |

### forTenant()

```php
public function forTenant(object|string|int $tenant): self
```

A copy whose queries and writes of the documents with a #[Tenant] only see the ones of this tenant. The copy shares the
connection and its transaction; this store is unchanged. Without forTenant() or allTenants(), a query or a write of
such a document throws.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$tenant` | `int\|string\|object` |  | a document, such as the customer of the request, or the value of the property with the #[Tenant]: an id, an ObjectId or a BackedEnum |

### allTenants()

```php
public function allTenants(): self
```

A copy that reads and writes the documents of every tenant, for administration and commands.

### reference()

```php
public function reference(string $class, object|string|int $id): object
```

A document of which only the key is known, without a query: to write or compare a reference, such as
`new Order($store->reference(Customer::class, $id))`. Reading another property throws a LogicException.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string<T>` |  | the class of the document |
| `$id` | `int\|string\|object` |  | its key |

**Returns** `T`

**Throws** `MappingException`: when the value is not the one of a key of this class

### insert()

```php
public function insert(object ...$documents): void
```

Inserts the documents, and gives an ObjectId to the ones whose key has this type and no value. A document that refers
to another one can be given with it, in any order.
Several documents are inserted in a transaction, all of them or none: it needs a replica set.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | the documents to insert, of one or several classes |

**Throws** `InvalidArgumentException`: when a property has no value, or one of another type

**Throws** `\MongoDB\Driver\Exception\BulkWriteException`: when MongoDB refuses a document, such as a duplicate key

### upsert()

```php
public function upsert(\Closure $key, object ...$documents): void
```

Inserts the documents, or updates the one that has the same key: `upsert(fn(Product $p) => $p->sku, ...$products)`.
The key is the one of the document or a #[Unique] of its class, whose index must exist: MongoDB would otherwise insert
two documents when two requests do it at the same time. Every initialized property is written, except the key. Each
document gets the key of the one that is stored. Several documents are written in a transaction.
A document with a #[SoftDelete] that was deleted is restored. The key contains the #[Tenant], if there is one.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(T): mixed` |  | the property of the key, or an array of them for several properties |
| `...$documents` | `T` |  | documents of a single class |

**Throws** `LogicException`: when the key is not a unique key of the class, or when the class has a #[Version]

**Throws** `InvalidArgumentException`: when the documents are not of the same class, or two of them have the same key

**Throws** `\MongoDB\Driver\Exception\Exception`: when MongoDB refuses the command

### insertMissing()

```php
public function insertMissing(\Closure $key, object ...$documents): void
```

Inserts the documents whose key is not stored, and leaves the ones that have it unchanged:
`insertMissing(fn(Product $p) => $p->sku, ...$products)`. Each document gets the key of the one that is stored, inserted
or not. The rules of upsert() apply.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(T): mixed` |  | the property of the key, or an array of them for several properties |
| `...$documents` | `T` |  | documents of a single class |

**Throws** `LogicException`: as upsert()

**Throws** `InvalidArgumentException`: as upsert()

**Throws** `\MongoDB\Driver\Exception\Exception`: as upsert()

### update()

```php
public function update(object ...$documents): void
```

Writes every initialized property of the documents, by key: a null removes its field, and the fields that the class
does not have are kept. Several documents are updated in a transaction. A document that no longer exists is not an
error, unless it has a #[Version]: use track() to write only the fields that changed.

An embedded object is written as a whole, without the fields that its class does not have.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | the documents to update |

**Throws** `StaleEntityException`: when a document with a #[Version] was changed since it was loaded

**Throws** `WriteConflictException`: when another transaction changes one of the documents at the same time

**Throws** `LogicException`: when a list of references was not loaded entirely, and changed

**Throws** `\MongoDB\Driver\Exception\Exception`: when MongoDB refuses the command

### delete()

```php
public function delete(object ...$documents): void
```

Deletes the documents by key. Several documents are deleted in a transaction. The references to them are kept: MongoDB
has no foreign keys.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | the documents to delete |

**Throws** `StaleEntityException`: when a document with a #[Version] was changed since it was loaded

**Throws** `WriteConflictException`: when another transaction changes one of the documents at the same time

**Throws** `\MongoDB\Driver\Exception\Exception`: when MongoDB refuses the command

### softDelete()

```php
public function softDelete(object ...$documents): void
```

Marks documents with a #[SoftDelete] as deleted now, by key, and sets their property: the queries leave them out from
then on. Several documents are written in a transaction.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | the documents to mark as deleted |

**Throws** `LogicException`: when a document has no #[SoftDelete]

**Throws** `StaleEntityException`: when a document with a #[Version] was changed since it was loaded

**Throws** `WriteConflictException`: when another transaction changes one of the documents at the same time

### restore()

```php
public function restore(object ...$documents): void
```

Restores documents marked as deleted by softDelete(): their date of deletion becomes null. Several documents are
written in a transaction.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | the documents to restore |

**Throws** `LogicException`: when a document has no #[SoftDelete]

**Throws** `StaleEntityException`: when a document with a #[Version] was changed since it was loaded

**Throws** `WriteConflictException`: when another transaction changes one of the documents at the same time

### track()

```php
public function track(object ...$documents): \Eyrie\Document\DocumentTracker
```

Follows the changes of documents, to write only the fields that changed:
`$tracker = $store->track($order); $order->note = 'Fragile'; $tracker->save();`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | documents loaded or inserted before |

### warm()

```php
public function warm(iterable $paths): array
```

Translates the closures on the documents of the given files or directories into the cache, so that no request
translates them. Run it on deployment, after clearing the cache directory: the Symfony and Laravel commands do it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$paths` | `iterable<string>` |  | the files or directories of the code that holds queries |

**Returns** `array{compiled: int, errors: list<string>}`: the number of closures translated, and the errors of those that cannot be: fail the deployment when there are some

### transaction()

```php
public function transaction(\Closure $work): mixed
```

Runs the closure in a transaction: committed when it returns, cancelled when it throws, and the exception is thrown
again. Every query of this store belongs to it. It needs a replica set, even of one server: a LogicException tells it.

MongoDB has no savepoint: when a nested call fails, or a command in it, the whole transaction is cancelled and the next
commands are refused. Two transactions that change the same document do not wait for each other: the second one throws a
WriteConflictException, and can be run again.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$work` | `\Closure(self): T` |  | receives this store |

**Returns** `T`: the return value of the closure

## DocumentQuery

```php
final class Eyrie\Document\DocumentQuery
```

Immutable query on the documents of a class, with the operators of Query: every one returns a new instance. A `foreach`
on it reads the results by batches, for the ones that do not fit in memory.

In the signatures, `D` is the class of the document, received by every closure, and `R` the type of the results: the
document, or what select() returns.

### document()

```php
public function document(): string
```

The class of the documents that the query reads.

**Returns** `class-string<D>`

### where()

```php
public function where(\Closure $predicate): self
```

Keeps the documents for which the closure is true:
`where(fn(Order $o) => $o->shipping->country === 'FR' && array_any($o->lines, fn(Line $l) => $l->sku === $sku))`.
The closure is translated to the query language of MongoDB, with the meaning that it has in PHP. Several calls are
combined with AND. The variables of the closure are always compared as values, and never read as operators.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `\Closure(D): mixed` |  | receives the document, returns a condition |

**Returns** `self<D, R>`

### wherePath()

```php
public function wherePath(string $path, string $operator, mixed $value, bool $ignoreCase = false): self
```

Filters on a property known at run time, such as a filter sent by a client: `wherePath('shipping.country', '=', 'FR')`.
The path is checked against the mapping.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$path` | `string` |  | property names separated by dots |
| `$operator` | `'='\|'<>'\|'<'\|'<='\|'>'\|'>='\|'in'\|'startsWith'\|'endsWith'\|'contains'` |  | the comparison |
| `$value` | `mixed` |  | the value compared, a list for `in` |
| `$ignoreCase` | `bool` | `false` | for startsWith, endsWith and contains: compares in lower case |

**Returns** `self<D, R>`

**Throws** `InvalidArgumentException`: when the operator is unknown

### orderBy()

```php
public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
```

Sorts the results by a value: `orderBy(fn(Order $o) => $o->createdAt)`. Several calls sort by the first key, then by
the next ones. The documents without value come first in ascending order, as MongoDB sorts them: an index then gives
the order. This differs from the ORM, where they come last.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(D): mixed` |  | receives the document, returns the value to sort by |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default; orderByDescending() is a shortcut for Descending |

**Returns** `self<D, R>`

### orderByDescending()

```php
public function orderByDescending(\Closure $key): self
```

Sorts the results by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(D): mixed` |  | receives the document, returns the value to sort by |

**Returns** `self<D, R>`

### orderByPath()

```php
public function orderByPath(string $path, \SortDirection $direction = \SortDirection::Ascending): self
```

Sorts by a property known at run time, such as a sort field sent by a client: `orderByPath('shipping.city')`. The path
is checked against the mapping.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$path` | `string` |  | property names separated by dots |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default |

**Returns** `self<D, R>`

**Throws** `UntranslatableExpression`: when the query runs, if the path is not a property of the document

### select()

```php
public function select(\Closure $projection): self
```

Returns something else than the documents: a value, an array or an object built from their fields, such as
`select(fn(Order $o) => ['number' => $o->number, 'city' => $o->shipping->city])` or
`select(fn(Order $o) => new OrderSummary($o->number, count($o->lines)))`. The server only sends the fields used, and
include() is ignored.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$projection` | `\Closure(D): S` |  | receives the document, returns the result |

**Returns** `self<D, S>`

### distinct()

```php
public function distinct(): self
```

Keeps a single one of the equal results: `select(fn(Order $o) => $o->shipping->country)->distinct()`.

**Returns** `self<D, R>`

### groupBy()

```php
public function groupBy(\Closure $key, \Closure $result): \Eyrie\Document\DocumentGroups
```

Groups the documents by a key, and turns each group into a result with the native PHP functions:
`count($rows)`, `array_sum(array_column($rows, 'total'))`, `min()` and `max()` of `array_map(fn(...) => ..., $rows)`.
`groupBy(fn(Order $o) => $o->shipping->city, fn(string $city, array $orders) => ['city' => $city, 'total' => array_sum(array_column($orders, 'total'))])`.
An array groups by several values: `groupBy(fn(Order $o) => [$o->status, $o->paid], fn(array $key, array $orders) => ...)`,
where `$key[0]` is the status. The documents without a value are one group, whose key is null.
What follows applies to the groups: see DocumentGroups.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(D): K` |  | receives the document, returns the key of its group: a value, or an array of values |
| `$result` | `\Closure(K, non-empty-list<D>): S` |  | receives the key and the rows of a group, which always has rows |

**Returns** `DocumentGroups<S>`

**Throws** `LogicException`: when the query runs, if orderBy(), take(), skip() or distinct() come before it

### elements()

```php
public function elements(\Closure $list): \Eyrie\Document\DocumentElements
```

Starts a query on the elements of a list, one result for each: `elements(fn(Order $o) => $o->lines)`. The closures
that follow receive an element, and can take its document as a second parameter:
`->where(fn(Line $l, Order $o) => $l->sku === $sku && $o->paid)`. A condition on the elements uses an index of the
list, as array_any() does.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$list` | `\Closure(D): iterable<E>` |  | receives the document, returns the list: a property with #[ListOf], or a part of it with array_filter() |

**Returns** `DocumentElements<E, D>`

### take()

```php
public function take(int $count): self
```

Keeps the first results only. Use it after orderBy(): without an order, MongoDB returns the documents in any order.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of results |

**Returns** `self<D, R>`

### skip()

```php
public function skip(int $count): self
```

Leaves out the first results. The server still reads the documents that it skips.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of results to leave out |

**Returns** `self<D, R>`

### withDeleted()

```php
public function withDeleted(): self
```

Reads the documents of a class with a #[SoftDelete] that were deleted too.

**Returns** `self<D, R>`

### onlyDeleted()

```php
public function onlyDeleted(): self
```

Reads only the documents of a class with a #[SoftDelete] that were deleted.

**Returns** `self<D, R>`

### include()

```php
public function include(\Closure $navigation, \Closure ...$then): self
```

Loads references with the documents: `include(fn(Order $o) => $o->customer)`, or several paths with
`include(fn(Order $o) => [$o->customer->country, $o->warehouse])`. Each reference of a path is loaded with a second
query, whatever the number of documents. The collections of #[ReferencedBy] and the lists of references are loaded in
the same way:
- the next closures start from the documents of a collection: `include(fn(Customer $c) => $c->orders, fn(Order $o) => $o->warehouse)`
- array_filter() loads a part of it: `include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 100))`.

A reference that is not included stays uninitialized: reading it throws an Error of PHP. A reference to a document that
no longer exists is null, or throws a LogicException when its property cannot be null; it is left out of a list. Ignored
with select().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$navigation` | `\Closure(D): mixed` |  | receives the document, returns a reference, a path of references, or an array of them |
| `...$then` | `\Closure` |  | the next steps, from the documents of the collection reached before |

**Returns** `self<D, R>`

### count()

```php
public function count(): int
```

Number of matching documents, after take() and skip().

### any()

```php
public function any(?\Closure $predicate = null): bool
```

Whether a document matches: `any()`, or `any(fn(Order $o) => $o->total > 500)` as a shortcut of where().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `(\Closure(D): mixed)\|null` | `null` | an extra condition |

### sum()

```php
public function sum(\Closure $selector): int|float
```

Sum of a value over the matching documents: 0 when there is none, as array_sum([]).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(D): (int\|float\|null)` |  | receives the document, returns the value to add up |

**Throws** `LogicException`: when the closure returns something else than a single number

### average()

```php
public function average(\Closure $selector): ?float
```

Average of a value over the matching documents, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(D): (int\|float\|null)` |  | receives the document, returns the value |

**Throws** `LogicException`: when the closure returns something else than a single number

### min()

```php
public function min(\Closure $selector): mixed
```

Smallest value over the matching documents, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(D): V` |  | receives the document, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### max()

```php
public function max(\Closure $selector): mixed
```

Largest value over the matching documents, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(D): V` |  | receives the document, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### toCommand()

```php
public function toCommand(): array
```

The command sent to MongoDB, without running it: to read in a test or a log.

**Returns** `array{aggregate: string, pipeline: list<array<string, mixed>>}`: the collection, and the stages of the aggregation

### getIterator()

```php
public function getIterator(): \Generator
```

Reads the results by batches: `foreach ($query as $order)`.

**Returns** `\Generator<int, R>`

**Throws** `MappingException`: when a document has not the fields of its class

### toList()

```php
public function toList(): array
```

Runs the query and returns all its results.

**Returns** `list<R>`

**Throws** `MappingException`: when a document has not the fields of its class

### first()

```php
public function first(): mixed
```

Runs the query and returns the first result, or null when there is none. Use orderBy() to choose which one.

**Returns** `R|null`

### page()

```php
public function page(int $size, ?string $cursor = null): \Eyrie\Page
```

One page of the results, by cursor: it starts after the last document of the previous page, which MongoDB finds in an
index, however far it is: `#[Index('createdAt', 'id')]` for an order by date, in both directions. The key ends the
order, so that pages do not overlap on equal values. The cursor holds the sorted values of a document, readable by the
client.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$size` | `int` |  | number of documents, at least one |
| `$cursor` | `string\|null` | `null` | next or previous of another page of this query, null for the first page |

**Returns** `Page<R>`

**Throws** `InvalidCursorException`: when the cursor is invalid, or was built for another order

### softDelete()

```php
public function softDelete(): int
```

Marks the matching documents of a class with a #[SoftDelete] as deleted now, in one command.

**Returns** `int`: number of deleted documents

**Throws** `LogicException`: after take(), skip() or fromPipeline()

### delete()

```php
public function delete(): int
```

Deletes the matching documents in one command, without loading them:
`$store->from(Session::class)->where(fn(Session $s) => $s->expiresAt < $now)->delete()`.

On a class with a #[SoftDelete], the documents already deleted are left out: use withDeleted() to purge them.

**Returns** `int`: number of deleted documents

**Throws** `LogicException`: after take(), skip() or fromPipeline()

### update()

```php
public function update(\Closure $values): int
```

Updates the matching documents in one command, without loading them: `update(fn(User $u) => ['age' => $u->age + 1])`.
Each document is changed atomically, lists included: two requests that add an element at the same time both succeed.

- add elements: `['tags' => [...$a->tags, $tag]]`
- remove some: `['tags' => array_values(array_filter($a->tags, fn(string $t) => $t !== $old))]`

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$values` | `\Closure(D): array<string, mixed>` |  | new values by property, computed from the document |

**Returns** `int`: number of matching documents

**Throws** `LogicException`: after take(), skip() or fromPipeline()

## DocumentElements

```php
final class Eyrie\Document\DocumentElements
```

Immutable query on the elements of a list, one result for each: see DocumentQuery::elements(). Every closure receives the
element, and can take its document as a second parameter: `->where(fn(Line $l, Order $o) => $l->sku === $sku && $o->paid)`.

The elements are values: they are changed with DocumentQuery::update(), or with their document.

### where()

```php
public function where(\Closure $predicate): self
```

Keeps the elements for which the closure is true: `where(fn(Line $l) => $l->sku === $sku && $l->quantity > 5)`. An
index of the list finds the documents that have such an element. Several calls are combined with AND: one call finds
the documents that have a single element with all its conditions.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `\Closure(E, D): mixed` |  | receives the element and its document, returns a condition |

**Returns** `self<E, D, R>`

### orderBy()

```php
public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
```

Sorts the elements by a value: `orderBy(fn(Line $l) => $l->sku)`. Without it, they come in the order of their
documents, then of the list. The elements without value come first in ascending order, as in DocumentQuery::orderBy().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E, D): mixed` |  | receives the element and its document, returns the value to sort by |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default; orderByDescending() is a shortcut for Descending |

**Returns** `self<E, D, R>`

### orderByDescending()

```php
public function orderByDescending(\Closure $key): self
```

Sorts the elements by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E, D): mixed` |  | receives the element and its document, returns the value to sort by |

**Returns** `self<E, D, R>`

### take()

```php
public function take(int $count): self
```

Keeps the first elements only.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of elements |

**Returns** `self<E, D, R>`

### skip()

```php
public function skip(int $count): self
```

Leaves out the first elements.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of elements to leave out |

**Returns** `self<E, D, R>`

### select()

```php
public function select(\Closure $projection): self
```

Returns something else than the elements, such as
`select(fn(Line $l, Order $o) => ['order' => $o->number, 'sku' => $l->sku])`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$projection` | `\Closure(E, D): S` |  | receives the element and its document, returns the result |

**Returns** `self<E, D, S>`

### distinct()

```php
public function distinct(): self
```

Keeps a single one of the equal results: `elements(fn(Article $a) => $a->tags)->distinct()`.

**Returns** `self<E, D, R>`

### groupBy()

```php
public function groupBy(\Closure $key, \Closure $result): \Eyrie\Document\DocumentGroups
```

Groups the elements by a key, as DocumentQuery::groupBy() does with the documents:
`groupBy(fn(Line $l) => $l->sku, fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))])`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E, D): K` |  | receives the element and its document, returns the key of its group |
| `$result` | `\Closure(K, non-empty-list<E>): S` |  | receives the key and the elements of a group |

**Returns** `DocumentGroups<S>`

**Throws** `LogicException`: when the query runs, if orderBy(), take(), skip() or distinct() come before it

### count()

```php
public function count(): int
```

Number of elements, after distinct(), take() and skip().

### any()

```php
public function any(?\Closure $predicate = null): bool
```

Whether an element matches: `any()`, or `any(fn(Line $l) => $l->quantity > 100)` as a shortcut of where().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `(\Closure(E, D): mixed)\|null` | `null` | an extra condition |

### sum()

```php
public function sum(\Closure $selector): int|float
```

Sum of a value over the elements: 0 when there is none, as array_sum([]).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E, D): (int\|float\|null)` |  | receives the element and its document, returns the value to add up |

**Throws** `LogicException`: when the closure returns something else than a single number

### average()

```php
public function average(\Closure $selector): ?float
```

Average of a value over the elements, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E, D): (int\|float\|null)` |  | receives the element and its document, returns the value |

**Throws** `LogicException`: when the closure returns something else than a single number

### min()

```php
public function min(\Closure $selector): mixed
```

Smallest value over the elements, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E, D): V` |  | receives the element and its document, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### max()

```php
public function max(\Closure $selector): mixed
```

Largest value over the elements, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E, D): V` |  | receives the element and its document, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### toCommand()

```php
public function toCommand(): array
```

The command sent to MongoDB, without running it: to read in a test or a log.

**Returns** `array{aggregate: string, pipeline: list<array<string, mixed>>}`: the collection, and the stages of the aggregation

### getIterator()

```php
public function getIterator(): \Generator
```

Reads the results by batches: `foreach ($query as $line)`.

**Returns** `\Generator<int, R>`

**Throws** `MappingException`: when an element has not the fields of its class

### toList()

```php
public function toList(): array
```

Runs the query and returns all its results.

**Returns** `list<R>`

**Throws** `MappingException`: when an element has not the fields of its class

### first()

```php
public function first(): mixed
```

Runs the query and returns the first result, or null when there is none. Use orderBy() to choose which one.

**Returns** `R|null`

## DocumentGroups

```php
final class Eyrie\Document\DocumentGroups
```

The groups of DocumentQuery::groupBy(). As in PHP on the list of results, the closures receive the result of each group:
`->where(fn(Sales $s) => $s->total > 100)->orderByDescending(fn(Sales $s) => $s->total)->take(10)`.
Immutable: every operator returns a new instance.

### where()

```php
public function where(\Closure $predicate): self
```

Keeps the groups whose result matches: `where(fn(Sales $s) => $s->total > 100)`. The closure receives the result built
by groupBy(), and reads its properties or keys.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `\Closure(S): mixed` |  | receives the result of a group, returns a condition |

**Returns** `self<S>`

### orderBy()

```php
public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
```

Orders the groups by their result: `orderBy(fn(Sales $s) => $s->total)`. Without it, and for equal results, the groups
are ordered by key.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(S): mixed` |  | receives the result of a group, returns the value to sort by |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default |

**Returns** `self<S>`

### orderByDescending()

```php
public function orderByDescending(\Closure $key): self
```

Orders the groups by their result, largest first: `orderByDescending(fn(Sales $s) => $s->total)->take(10)` keeps the
ten best.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(S): mixed` |  | receives the result of a group, returns the value to sort by |

**Returns** `self<S>`

### take()

```php
public function take(int $count): self
```

Keeps the first groups only.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of groups |

**Returns** `self<S>`

### skip()

```php
public function skip(int $count): self
```

Leaves out the first groups.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of groups to leave out |

**Returns** `self<S>`

### count()

```php
public function count(): int
```

Number of groups, after where(), take() and skip().

### toCommand()

```php
public function toCommand(): array
```

The command sent to MongoDB, without running it: to read in a test or a log.

**Returns** `array{aggregate: string, pipeline: list<array<string, mixed>>}`: the collection, and the stages of the aggregation

### toList()

```php
public function toList(): array
```

Runs the query and returns the result of every group.

**Returns** `list<S>`

### first()

```php
public function first(): mixed
```

Runs the query and returns the result of the first group, or null when there is none.

**Returns** `S|null`

## DocumentTracker

```php
final class Eyrie\Document\DocumentTracker
```

Opt-in change tracking of the given documents: save() writes the fields changed since they were tracked.

### track()

```php
public function track(object ...$documents): void
```

Takes a snapshot of more documents, such as ones inserted after the tracker was created.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$documents` | `object` |  | documents loaded or inserted before |

### save()

```php
public function save(): int
```

Writes the fields that changed since the snapshot of each document. Several documents are written in a transaction:
all the changes are written or none. The snapshots then follow the written values, so that a second save() writes
nothing.

A list that changed is written as a whole: use DocumentQuery::update() for a list that several requests change.

**Returns** `int`: number of updated documents

**Throws** `StaleEntityException`: when a document with a #[Version] was changed since it was loaded

**Throws** `WriteConflictException`: when another transaction changes one of the documents at the same time

**Throws** `LogicException`: when a list of references was not loaded entirely, and changed

**Throws** `\MongoDB\Driver\Exception\Exception`: when MongoDB refuses the command

## Indexes

```php
final class Eyrie\Document\Indexes
```

The indexes that the documents declare with #[Index] and #[Unique], compared with the ones of the database. An index is
never removed nor replaced.

### Constructor

```php
public function __construct(\Eyrie\Document\DocumentStore $store, iterable $paths)
```

The indexes of the documents found in the given paths: `new Indexes($store, [__DIR__.'/src'])`. The `eyrie.php` of
vendor/bin/eyrie returns it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$store` | `DocumentStore` |  | the database to compare or to change |
| `$paths` | `iterable<string>` |  | the files or directories that hold the documents |

### check()

```php
public function check(): array
```

Compares the indexes.

**Returns** `array{missing: list<string>, different: list<string>, undeclared: list<string>}`: what to do for each index: to create, to replace by hand, and the ones that no document declares, such as a text index

### create()

```php
public function create(): array
```

Creates the missing indexes. MongoDB keeps the collection available for reads and writes meanwhile.

**Returns** `list<string>`: the indexes that were created

**Throws** `\MongoDB\Driver\Exception\Exception`: when the server refuses one, such as a unique index on repeated values

## Document

```php
attribute Eyrie\Document\Mapping\Document
```

A class stored as a document of MongoDB. Its fields have the names of its properties, and its key is its property `id`,
or the one with #[PrimaryKey]. The attributes #[Index], #[Unique], #[Version], #[NotMapped], #[ReferencedBy], #[Tenant]
and #[SoftDelete] have the same meaning as on an entity.

**Applies to:** a class

### Options

```php
public function __construct(?string $collection = null)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$collection` | `string\|null` | `null` | the collection, by default the name of the class in snake case: `OrderLine` gives `order_line` |

## ListOf

```php
attribute Eyrie\Document\Mapping\ListOf
```

The type of the elements of a list, in an `array` property: `#[ListOf(Line::class)]`, `#[ListOf('string')]`. The queries
can look into the list. Without it, an `array` holds free data, stored as it is.

**Applies to:** a property

### Options

```php
public function __construct(string $type)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$type` | `string` |  | a class (a value object, an enum, a date, a document, which is stored as its key), or `int`, `float`, `string` or `bool` |

## StoredAs

```php
attribute Eyrie\Document\Mapping\StoredAs
```

The name of a field, when it is not the one of the property: `#[StoredAs('created')] public DateTimeImmutable $createdAt`.

**Applies to:** a property

### Options

```php
public function __construct(string $name)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$name` | `string` |  | the name of the field in the documents |
