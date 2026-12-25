---
title: Ostrel
description: Die Listen einer Ostrel-API mit Eyrie-Abfragen paginieren, filtern und sortieren.
source_blob: e4243655f027
---

[Ostrel][ostrel] ist ein API-Framework auf Basis von Symfony. Seine Listen erhalten eine `Pagination`, eine `Sort` und ein Filter-DTO und geben eine `Page` zurück. Eyrie stellt für seine Abfragen dieselben Services bereit, die die Doctrine-Bridge von Ostrel für einen `QueryBuilder` bereitstellt.

Die `Page` und `CursorPage` dieser Seite sind die Klassen von Ostrel, in `Ostrel\Pagination`. Sie sind nicht `Eyrie\Page`, das [`Query::page()`](queries.md#paginieren) ohne Ostrel zurückgibt.

## Die Services registrieren

`QueryPaginator` und `QueryFilter` werden nicht vom Bundle von Eyrie registriert: Deklariere sie in deinen Services. `QueryPaginator` erhält das `ObjectMapperInterface` von Symfony per Autowiring, um die Elemente auf ein DTO abzubilden.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

## Paginieren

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

- sortiert nach den Feldern der `Sort`, nach der Sortierung der Abfrage, dann nach Primärschlüssel, damit sich die Seiten nicht überschneiden;
- liest die sortierten Felder als Eigenschaften der Entität; `sortFields` gibt den Pfad der anderen an, etwa `author.name`;
- zählt die Zeilen für die Gesamtzahl der `Page`, außer bei `count: false`;
- bildet die Elemente mit dem ObjectMapper von Symfony auf ein DTO ab, wenn eine Klasse angegeben ist, und gibt andernfalls die Ergebnisse der Abfrage zurück.

Mit einer Klasse `$map` löst `QueryPaginator` `Eyrie\Exception\LogicException` aus („Mapping the items needs the ObjectMapper of Symfony“), wenn er ohne ObjectMapper erstellt wurde, und („Only objects can be mapped“), wenn die Abfrage Werte auswählt, die keine Objekte sind, etwa `select(fn(Book $b) => $b->title)`. Siehe die [API-Referenz](../api/bridges.md#paginate).

## Mit einem Cursor paginieren

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // the cursor and the size requested by the client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` erhält dieselben Argumente wie `paginate()`, abgesehen von `count`: Eine Seite per Cursor hat keine Gesamtzahl. Es gibt eine `CursorPage` zurück, mit den Cursorn der nächsten und der vorherigen Seite. Eine Seite beginnt nach dem letzten Element der vorherigen: Sie ist weit hinten in der Liste so schnell wie auf der ersten Seite, sofern ein Index der Sortierung folgt. Ein fehlerhafter Cursor oder einer, der für eine andere Sortierung erstellt wurde, löst die `InvalidPaginationException` von Ostrel aus, einen 400-Fehler für den Client. Ohne Ostrel liefert [`page()`](queries.md#paginieren) dieselben Seiten.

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

## Filtern

`QueryFilter::apply()` erhält dieselben Filter-DTOs wie die Doctrine-Bridge von Ostrel, mit `#[FilterBy]`, und gibt die gefilterte Abfrage zurück. Eine Eigenschaft, die `null` ist, eine leere Liste oder ein leerer Text für einen Textoperator wird ignoriert. Eine Liste mit dem Operator `Equal` wird zu einer `IN`-Bedingung; eine Liste mit einem anderen Operator löst `Eyrie\Exception\LogicException` aus. Die Textoperatoren `Contains` und `StartsWith` ignorieren Groß- und Kleinschreibung. Das `field` von `#[FilterBy]` ist ein Pfad von Eigenschaften, etwa `author.name`.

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

Ein verschachteltes Objekt wird auf das Feld seiner Eigenschaft angewendet:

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

## Aktuelle Einschränkungen

- **Filterwerte werden nicht gegen den Wertebereich ihrer Spalte geprüft.** Die Doctrine-Bridge von Ostrel lehnt eine für ihre Spalte zu große Zahl vor der Abfrage ab. `QueryFilter` tut das nicht: Ein Filterwert wie 3.000.000.000 auf einer `INTEGER`-Spalte erreicht die Datenbank, die eine `\PDOException` auslöst, einen 500-Fehler statt eines 400. Die Spalten, die Eyrie für einen `int` erstellt, nehmen jede PHP-Ganzzahl auf: Nur die von einem anderen Werkzeug erstellten Spalten sind betroffen. Validiere bei Bedarf den Wertebereich einer solchen Filtereigenschaft selbst.

[ostrel]: https://github.com/Ostrel-php/ostrel
