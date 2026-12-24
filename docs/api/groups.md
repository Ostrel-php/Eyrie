---
title: "Groups"
description: "The groups of a query, returned by groupBy()."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Groups` is returned by `Query::groupBy()`. Its operators apply to the groups, as `HAVING` and `ORDER BY` of their results.

## Groups

```php
final class Eyrie\Groups
```

The groups of `Query::groupBy()`. As in PHP on the list of results, the closures receive the result of each group:
`->where(fn(Sales $s) => $s->total > 100)->orderByDescending(fn(Sales $s) => $s->total)->take(10)`.
Immutable: every operator returns a new instance.

### where()

```php
public function where(\Closure $predicate): self
```

Keeps the groups whose result matches, `HAVING` in SQL: `where(fn(Sales $s) => $s->total > 100)`. The closure receives
the result built by groupBy(), and reads its properties or keys.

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

### toSql()

```php
public function toSql(): array
```

The SQL of the grouped query and its parameters, without running it.

**Returns** `array{0: string, 1: list<mixed>}`: the statement, and the values of its `?`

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
