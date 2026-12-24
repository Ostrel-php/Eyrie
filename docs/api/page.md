---
title: "Page"
description: "A page of results, returned by Query::page()."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Page` holds the entities of a page, and the cursors of the next and previous pages.

## Page

```php
final class Eyrie\Page
```

A page of `Query::page()`. Its cursors lead to the next and previous pages, null at the ends of the results.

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
