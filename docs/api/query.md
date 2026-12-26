---
title: "Query"
description: "The operators of a query on an entity, and the methods that run it."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Query` is created by `$db->from(Entity::class)`. Each operator returns a new query, so that a query can be kept and reused. Nothing is sent to the database before a method that runs it: `toList()`, `first()`, `count()`, `any()`, the aggregates, `page()`, `foreach`, `delete()`, `update()` and `softDelete()`. The closures are translated at that moment, or by `warm()` and the code tools.

## Query

```php
final class Eyrie\Query
```

Immutable LINQ-style query: every operator returns a new instance. A `foreach` on it reads the results by batches, for
the ones that do not fit in memory.

In the signatures, `E` is the class of the entity, received by every closure, and `R` the type of the results: the
entity, or what select() returns.

### entity()

```php
public function entity(): string
```

The class of the entity that the query reads.

**Returns** `class-string<E>`

### where()

```php
public function where(\Closure $predicate): self
```

Keeps the rows for which the closure is true: `where(fn(User $u) => $u->age >= 18 && $u->country?->code === 'FR')`.
The closure is translated to SQL, with the meaning that it has in PHP: see the translation rules. Several calls are
combined with AND. The variables of the closure, such as `$min` in `fn(User $u) => $u->age >= $min`, are sent as
parameters.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `\Closure(E): mixed` |  | receives the entity, returns a condition |

**Returns** `self<E, R>`

### orderBy()

```php
public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
```

Sorts the results by a value: `orderBy(fn(User $u) => $u->lastName)`. Several calls sort by the first key, then by the
next ones. Null values come last in ascending order and first in descending order, on every database, as on PostgreSQL.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E): mixed` |  | receives the entity, returns the value to sort by |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default; orderByDescending() is a shortcut for Descending |

**Returns** `self<E, R>`

### orderByPath()

```php
public function orderByPath(string $path, \SortDirection $direction = \SortDirection::Ascending): self
```

Sorts by a property known at run time, such as a sort field sent by a client: `orderByPath('user.email')`. The path
is checked against the mapping, and may go through relations to one entity.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$path` | `string` |  | property names separated by dots |
| `$direction` | `\SortDirection` | `\SortDirection::Ascending` | Ascending by default |

**Returns** `self<E, R>`

**Throws** `MappingException`: when the query runs, if the path is not a property of the entity

### wherePath()

```php
public function wherePath(string $path, string $operator, mixed $value, bool $ignoreCase = false): self
```

Filters on a property known at run time, such as a filter sent by a client: `wherePath('age', '>=', 18)`. The path is
checked against the mapping, and the value is sent as a parameter.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$path` | `string` |  | property names separated by dots |
| `$operator` | `'='\|'<>'\|'<'\|'<='\|'>'\|'>='\|'in'\|'startsWith'\|'endsWith'\|'contains'` |  | the comparison |
| `$value` | `mixed` |  | the value compared, a list for `in` |
| `$ignoreCase` | `bool` | `false` | for startsWith, endsWith and contains: compares in lower case |

**Returns** `self<E, R>`

**Throws** `InvalidArgumentException`: when the operator is unknown

**Throws** `MappingException`: when the query runs, if the path is not a property of the entity

### orderByDescending()

```php
public function orderByDescending(\Closure $key): self
```

Sorts the results by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E): mixed` |  | receives the entity, returns the value to sort by |

**Returns** `self<E, R>`

### select()

```php
public function select(\Closure $projection): self
```

Returns something else than the entities: a value, an array or an object built from the columns, such as
`select(fn(User $u) => ['name' => $u->firstName, 'country' => $u->country?->name])` or
`select(fn(User $u) => new UserSummary($u->id, $u->email))`. Only the columns used are read, and include() is ignored.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$projection` | `\Closure(E): S` |  | receives the entity, returns the result |

**Returns** `self<E, S>`

### take()

```php
public function take(int $count): self
```

Keeps the first results only, `LIMIT` in SQL. Use it after orderBy(): without an order, the database returns the rows
in any order.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of results |

**Returns** `self<E, R>`

### skip()

```php
public function skip(int $count): self
```

Leaves out the first results, `OFFSET` in SQL. The database still reads the rows that it skips: page() is faster on
large tables.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$count` | `int` |  | the number of results to leave out |

**Returns** `self<E, R>`

### withDeleted()

```php
public function withDeleted(): self
```

Reads the rows of an entity with a #[SoftDelete] that were deleted too.

**Returns** `self<E, R>`

### onlyDeleted()

```php
public function onlyDeleted(): self
```

Reads only the rows of an entity with a #[SoftDelete] that were deleted.

**Returns** `self<E, R>`

### distinct()

```php
public function distinct(): self
```

Keeps a single one of the equal results: `select(fn(User $u) => $u->country->code)->distinct()`.

**Returns** `self<E, R>`

### forUpdate()

```php
public function forUpdate(bool $skipLocked = false, bool $noWait = false): self
```

Locks the rows until the end of the transaction: another one waits before it changes or locks them. The rows of the
included relations are not locked.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$skipLocked` | `bool` | `false` | leaves out the rows that another transaction locked, instead of waiting: for a queue of jobs |
| `$noWait` | `bool` | `false` | throws LockNotAvailableException instead of waiting. PostgreSQL then aborts the transaction: run the query in a nested transaction() to go on after the exception |

**Returns** `self<E, R>`

### forShare()

```php
public function forShare(bool $skipLocked = false, bool $noWait = false): self
```

Locks the rows until the end of the transaction, sharing the lock with the other readers: another transaction can
read and share-lock them, but waits before it changes them or locks them with forUpdate(). On MariaDB, the rows of
the joined tables are locked too. The rows of the included collections are not locked.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$skipLocked` | `bool` | `false` | leaves out the rows that another transaction locked for update, instead of waiting |
| `$noWait` | `bool` | `false` | throws LockNotAvailableException instead of waiting: see forUpdate() |

**Returns** `self<E, R>`

### include()

```php
public function include(\Closure $navigation, \Closure ...$then): self
```

Loads relations with the entities: `include(fn(Order $o) => $o->user->country)` joins the relations to one entity,
`include(fn(User $u) => $u->orders)` loads a collection with a second query, and
`include(fn(User $u) => [$u->orders, $u->country])` loads several paths.
The next closures start from the entities reached by the previous one, to go through a collection:
`include(fn(Country $c) => $c->users, fn(User $u) => $u->orders)`.
`include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))` loads a part of a collection.
A relation that is not included stays uninitialized: reading it throws an Error of PHP. Ignored with select().
A nullable relation whose entity is hidden by a filter or the tenant is null: see Database::update() to write a copy.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$navigation` | `\Closure(E): mixed` |  | receives the entity, returns a relation, a path of relations, or an array of them |
| `...$then` | `\Closure` |  | the next steps, from the entities of the collection reached before |

**Returns** `self<E, R>`

**Throws** `LogicException`: when a path goes on after a collection, or several paths are followed by $then

### groupBy()

```php
public function groupBy(\Closure $key, \Closure $result): \Eyrie\Groups
```

Groups the rows by a key, and turns each group into a result with the native PHP functions:
`count($rows)`, `array_sum(array_column($rows, 'amount'))`, `min()` and `max()` of `array_map(fn(...) => ..., $rows)`.
`groupBy(fn(Order $o) => $o->user->id, fn(int $user, array $orders) => ['user' => $user, 'total' => array_sum(array_column($orders, 'amount'))])`.
An array groups by several values: `groupBy(fn(Order $o) => [$o->status, $o->country], fn(array $key, array $orders) => ...)`,
where `$key[0]` is the status.
What follows applies to the groups: see Groups.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `\Closure(E): K` |  | receives the entity, returns the key of its group: a value, or an array of values |
| `$result` | `\Closure(K, non-empty-list<E>): S` |  | receives the key and the rows of a group, which always has rows |

**Returns** `Groups<S>`

**Throws** `LogicException`: when orderBy(), take() or skip() come before it, or with distinct(), forUpdate() and forShare()

### count()

```php
public function count(): int
```

Number of matching rows, after distinct(), take() and skip().

### any()

```php
public function any(?\Closure $predicate = null): bool
```

Whether a row matches: `any()`, or `any(fn(Order $o) => $o->amount > 500)` as a shortcut of where(). Runs
`SELECT EXISTS (...)`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$predicate` | `(\Closure(E): mixed)\|null` | `null` | an extra condition |

### sum()

```php
public function sum(\Closure $selector): int|float
```

Sum of a value over the matching rows: 0 when there is none, as array_sum([]).
`$db->from(Order::class)->where(fn(Order $o) => $o->paid)->sum(fn(Order $o) => $o->amount)`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E): (int\|float\|null)` |  | receives the entity, returns the value to add up |

**Throws** `LogicException`: when the closure returns something else than a single value

### average()

```php
public function average(\Closure $selector): ?float
```

Average of a value over the matching rows, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E): (int\|float\|null)` |  | receives the entity, returns the value |

**Throws** `LogicException`: when the closure returns something else than a single value

### min()

```php
public function min(\Closure $selector): mixed
```

Smallest value over the matching rows, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E): V` |  | receives the entity, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### max()

```php
public function max(\Closure $selector): mixed
```

Largest value over the matching rows, null when there is none. Works on numbers, texts and dates.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$selector` | `\Closure(E): V` |  | receives the entity, returns the value |

**Returns** `V|null`

**Throws** `LogicException`: when the closure returns something else than a single value

### toSql()

```php
public function toSql(): array
```

The SQL of the query and its parameters, without running it: to read in a test or a log. The tenant, the filters and
the conditions of #[SoftDelete] are included.

**Returns** `array{0: string, 1: list<mixed>}`: the statement, and the values of its `?`

### getIterator()

```php
public function getIterator(): \Generator
```

Reads the results by batches, with a cursor of the database: `foreach ($query as $user)`. Outside of a transaction,
the server first computes the whole result.

**Returns** `\Generator<int, R>`

### toList()

```php
public function toList(): array
```

Runs the query and returns all its results: the entities, with the relations of include(), or what select() returns.

**Returns** `list<R>`

### first()

```php
public function first(): mixed
```

Runs the query with `LIMIT 1` and returns the first result, or null when there is none. Use orderBy() to choose which
one.

**Returns** `R|null`

### delete()

```php
public function delete(): int
```

Deletes the matching rows in one statement, without loading them: `$db->from(Session::class)->where(fn(Session $s) => $s->expiresAt < $now)->delete()`.
On an entity with a #[SoftDelete], the rows already deleted are left out: use withDeleted() to purge them.

**Returns** `int`: number of deleted rows

### update()

```php
public function update(\Closure $values): int
```

Updates the matching rows in one statement, without loading them: `update(fn(User $u) => ['age' => $u->age + 1])`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$values` | `\Closure(E): array<string, mixed>` |  | new values by property, computed from the columns of the entity |

**Returns** `int`: number of updated rows

### softDelete()

```php
public function softDelete(): int
```

Marks the matching rows of an entity with a #[SoftDelete] as deleted now, in one statement.

**Returns** `int`: number of deleted rows

### page()

```php
public function page(int $size, ?string $cursor = null): \Eyrie\Page
```

One page of the results, by cursor: it starts after the last row of the previous page, which the database finds in
an index, however far it is. The primary key ends the order, so that pages do not overlap on equal values.
The cursor holds the sorted values of a row, readable by the client.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$size` | `int` |  | number of rows, at least one |
| `$cursor` | `string\|null` | `null` | next or previous of another page of this query, null for the first page |

**Returns** `Page<R>`

**Throws** `InvalidCursorException`: when the cursor is invalid, or was built for another order

**Throws** `\PDOException`: when the database refuses the statement
