---
title: Ostrel
description: Paginate, filter and sort the lists of an Ostrel API with Eyrie queries.
---

[Ostrel](https://github.com/Ostrel-php/ostrel) is an API framework built on Symfony. Its lists receive a `Pagination`, a `Sort` and a filter DTO, and return a `Page`. Eyrie provides the same services for its queries as the Doctrine bridge of Ostrel provides for a `QueryBuilder`.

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

`QueryPaginator::paginate()`:

- sorts by the fields of the `Sort`, after the order of the query, then by primary key, so that pages do not overlap;
- reads the sorted fields as properties of the entity; `sortFields` gives the path of the others, such as `author.name`;
- counts the rows for the total of the `Page`, unless `count: false`;
- maps the items to a DTO with the ObjectMapper of Symfony when a class is given, and returns the results of the query otherwise.

Register both classes as services: `QueryPaginator` takes the `ObjectMapperInterface` of Symfony to map the items.

## Paginating by cursor

`paginateByCursor()` takes the same arguments, with a `CursorPagination`, and returns a `CursorPage`. A page starts after the last item of the previous one: it is as fast far in the list as on the first page, provided that an index follows the sort. A cursor built for another sort is refused with a 400 error. Without Ostrel, [`page()`](queries.md#paging) gives the same pages.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtering

`QueryFilter::apply()` takes the same filter DTOs as the Doctrine bridge of Ostrel, with `#[FilterBy]`, and returns the filtered query. A property without a value is ignored, a list becomes `= ANY(...)`, and the text operators ignore the case. The `field` of `#[FilterBy]` is a path of properties, such as `author.name`.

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

- A number out of the range of its column, such as 3,000,000,000 for an `INTEGER`, is an error of the database. The columns that Eyrie creates hold every PHP integer.
