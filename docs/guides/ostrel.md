---
title: Ostrel
description: Paginate, filter and sort the lists of an Ostrel API with Eyrie queries.
---

[Ostrel][ostrel] is an API framework built on Symfony. Its lists receive a `Pagination`, a `Sort` and a filter DTO, and return a `Page`. Eyrie provides the same services for its queries as the Doctrine bridge of Ostrel provides for a `QueryBuilder`.

The `Page` and `CursorPage` of this page are the classes of Ostrel, in `Ostrel\Pagination`. They are not `Eyrie\Page`, which [`Query::page()`](queries.md#paging) returns without Ostrel.

## Registering the services

`QueryPaginator` and `QueryFilter` are not registered by the bundle of Eyrie: declare them in your services. `QueryPaginator` receives the `ObjectMapperInterface` of Symfony by autowiring, to map the items to a DTO.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

## Paginating

```php
use Eyrie\Bridge\Ostrel\QueryFilter;
use Eyrie\Bridge\Ostrel\QueryPaginator;
use Ostrel\Attribute\GetList;
use Ostrel\Attribute\MapFilter;
use Ostrel\Pagination\Page;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;

#[GetList('/books', sortable: ['title', 'year', 'author'], defaultSort: 'title')]
public function list(Pagination $pagination, Sort $sort, #[MapFilter] BookFilter $filter = new BookFilter()): Page
{
    $query = $this->queryFilter->apply($this->db->from(Book::class), $filter);

    return $this->queryPaginator->paginate($query, $pagination, $sort, BookView::class, sortFields: ['author' => 'author.name']);
}
```

```php
public function paginate(
    Query $query,                 // the query of the list, with its own conditions and order
    Pagination $pagination,       // the page number and size requested by the client
    ?Sort $sort = null,           // the sort requested by the client
    ?string $map = null,          // the class of the DTO of each item; null returns the results of the query
    array $sortFields = [],       // paths of the sorted fields that are not properties, such as ['author' => 'author.name']
    bool $count = true,           // false: no COUNT query, and no total in the Page
): Page
```

`QueryPaginator::paginate()`:

- sorts by the fields of the `Sort`, after the order of the query, then by primary key, so that pages do not overlap;
- reads the sorted fields as properties of the entity; `sortFields` gives the path of the others, such as `author.name`;
- counts the rows for the total of the `Page`, unless `count: false`;
- maps the items to a DTO with the ObjectMapper of Symfony when a class is given, and returns the results of the query otherwise.

Given a `$map` class, `QueryPaginator` throws `Eyrie\Exception\LogicException` ("Mapping the items needs the ObjectMapper of Symfony") when it was created without an ObjectMapper, and ("Only objects can be mapped") when the query selects values that are not objects, such as `select(fn(Book $b) => $b->title)`. See the [API reference](../api/bridges.md#paginate).

## Paginating by cursor

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // the cursor and the size requested by the client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` takes the same arguments as `paginate()`, apart from `count`: a page by cursor has no total. It returns a `CursorPage`, with the cursors of the next and previous pages. A page starts after the last item of the previous one: it is as fast far in the list as on the first page, provided that an index follows the sort. A malformed cursor, or one built for another sort, throws Ostrel's `InvalidPaginationException`, a 400 error for the client. Without Ostrel, [`page()`](queries.md#paging) gives the same pages.

```php
use Eyrie\Bridge\Ostrel\QueryPaginator;
use Ostrel\Attribute\GetList;
use Ostrel\Pagination\CursorPage;
use Ostrel\Pagination\CursorPagination;
use Ostrel\Sorting\Sort;

#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtering

`QueryFilter::apply()` takes the same filter DTOs as the Doctrine bridge of Ostrel, with `#[FilterBy]`, and returns the filtered query. A property that is `null`, an empty list, or an empty text for a text operator is ignored. A list with the `Equal` operator becomes an `IN` condition; a list with another operator throws `Eyrie\Exception\LogicException`. The text operators, `Contains` and `StartsWith`, ignore the case. The `field` of `#[FilterBy]` is a path of properties, such as `author.name`.

```php
use Ostrel\Bridge\Doctrine\FilterBy;
use Ostrel\Bridge\Doctrine\FilterOperator;

final class BookFilter
{
    #[FilterBy(FilterOperator::Contains)]
    public ?string $title = null;

    #[FilterBy(FilterOperator::GreaterThanOrEqual, field: 'year')]
    public ?int $publishedAfter = null;

    #[FilterBy(field: 'author.name')]
    public ?string $author = null;
}
```

A nested object applies to the field of its property:

```php
final class YearRange
{
    #[FilterBy(FilterOperator::GreaterThanOrEqual)]
    public ?int $min = null;

    #[FilterBy(FilterOperator::LessThanOrEqual)]
    public ?int $max = null;
}

final class BookFilter
{
    public ?YearRange $year = null;   // year >= min AND year <= max
}
```

## Current limits

- **Filter values are not checked against the range of their column.** The Doctrine bridge of Ostrel refuses a number too large for its column before the query. `QueryFilter` does not: a filter value such as 3,000,000,000 on an `INTEGER` column reaches the database, which throws a `\PDOException`, a 500 error instead of a 400. The columns that Eyrie creates for an `int` hold every PHP integer: only the columns created by another tool are concerned. Validate the range of such a filter property yourself when needed.

[ostrel]: https://github.com/Ostrel-php/ostrel
