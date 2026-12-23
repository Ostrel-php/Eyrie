---
title: Ostrel
description: Die Listen einer Ostrel-API mit Eyrie-Abfragen paginieren, filtern und sortieren.
source_blob: fa0faf609944
---

[Ostrel](https://github.com/Ostrel-php/ostrel) ist ein auf Symfony aufbauendes API-Framework. Seine Listen erhalten eine `Pagination`, einen `Sort` und ein Filter-DTO und geben eine `Page` zurück. Eyrie stellt für seine Abfragen dieselben Services bereit, die die Doctrine-Bridge von Ostrel für einen `QueryBuilder` bereitstellt.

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

`QueryPaginator::paginate()`:

- sortiert nach den Feldern des `Sort`, nach der Sortierung der Abfrage und dann nach Primärschlüssel, damit sich die Seiten nicht überschneiden;
- liest die sortierten Felder als Eigenschaften der Entität; `sortFields` gibt den Pfad der übrigen an, etwa `author.name`;
- zählt die Zeilen für die Gesamtzahl der `Page`, außer bei `count: false`;
- mappt die Elemente mit dem ObjectMapper von Symfony auf ein DTO, wenn eine Klasse angegeben ist, und gibt andernfalls die Ergebnisse der Abfrage zurück.

Registriere beide Klassen als Services: `QueryPaginator` erhält das `ObjectMapperInterface` von Symfony, um die Elemente zu mappen.

## Mit einem Cursor paginieren

`paginateByCursor()` nimmt dieselben Argumente mit einer `CursorPagination` entgegen und gibt eine `CursorPage` zurück. Eine Seite beginnt nach dem letzten Element der vorherigen: Sie ist weit hinten in der Liste so schnell wie auf der ersten Seite, sofern ein Index der Sortierung folgt. Ein für eine andere Sortierung erstellter Cursor wird mit einem 400-Fehler abgelehnt. Ohne Ostrel liefert [`page()`](queries.md#paginieren) dieselben Seiten.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtern

`QueryFilter::apply()` erhält dieselben Filter-DTOs wie die Doctrine-Bridge von Ostrel, mit `#[FilterBy]`, und gibt die gefilterte Abfrage zurück. Eine Eigenschaft ohne Wert wird ignoriert, eine Liste wird zu `= ANY(...)`, und die Textoperatoren ignorieren die Groß- und Kleinschreibung. Das `field` von `#[FilterBy]` ist ein Pfad von Eigenschaften, etwa `author.name`.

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

Ein verschachteltes Objekt gilt für das Feld seiner Eigenschaft:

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

- Eine Zahl außerhalb des Bereichs ihrer Spalte, etwa 3.000.000.000 bei `INTEGER`, ist ein Fehler der Datenbank. Die von Eyrie erstellten Spalten fassen alle Ganzzahlen von PHP.
