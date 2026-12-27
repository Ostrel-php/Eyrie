---
title: "Page"
description: "A page of results: by cursor with Query::page(), or by number with Results."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Page` holds the entities of a page, and the cursors of the next and previous pages.

## Page

```php
final class Eyrie\Page
```

A page of `Query::page()` or `DocumentQuery::page()`. Its cursors lead to the next and previous pages, null at the ends of the results.

### $items

```php
public readonly array $items
```

### $next

```php
public readonly ?string $next
```

### $previous

```php
public readonly ?string $previous
```

### Constructor

```php
public function __construct(array $items, ?string $next, ?string $previous)
```

Created by Query::page(). Public, so that a test of an application can build a page.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$items` | `list<T>` |  | the results of the page, in the order of the query |
| `$next` | `string\|null` |  | the cursor of the next page, to give to page(); null on the last page |
| `$previous` | `string\|null` |  | the cursor of the previous page; null on the first page |

## Results

```php
final class Eyrie\Results implements \Countable
```

The results of a page, and the number of results of the query without its limits: `count($results)` runs a COUNT, and
`foreach` loads the page.

### Constructor

```php
public function __construct(\Eyrie\Query|\Eyrie\Document\DocumentQuery $query, int $offset = 0, ?int $limit = null)
```

The results of a query, whose limits are given apart.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$query` | `Query<*, T>\|DocumentQuery<*, T>` |  | without skip() nor take() |
| `$offset` | `int` | `0` | the number of results before the page |
| `$limit` | `int\|null` | `null` | the size of the page, null for all the results |

### count()

```php
public function count(): int
```

The number of results of the query, in all the pages.

**Returns** `non-negative-int`

### getIterator()

```php
public function getIterator(): \ArrayIterator
```

The results of the page, loaded once.

**Returns** `\ArrayIterator<int, T>`
