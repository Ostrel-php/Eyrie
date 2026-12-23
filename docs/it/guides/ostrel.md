---
title: Ostrel
description: Pagina, filtra e ordina le liste di un'API Ostrel con le query di Eyrie.
source_blob: fa0faf609944
---

[Ostrel](https://github.com/Ostrel-php/ostrel) è un framework per API basato su Symfony. Le sue liste ricevono una `Pagination`, un `Sort` e un DTO di filtro, e restituiscono una `Page`. Eyrie fornisce per le sue query gli stessi servizi che il bridge Doctrine di Ostrel fornisce per un `QueryBuilder`.

## Paginare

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

- ordina per i campi del `Sort`, dopo l'ordinamento della query, poi per chiave primaria, in modo che le pagine non si sovrappongano;
- legge i campi ordinati come proprietà dell'entità; `sortFields` fornisce il percorso degli altri, come `author.name`;
- conta le righe per il totale della `Page`, a meno di `count: false`;
- mappa gli elementi su un DTO con l'ObjectMapper di Symfony quando viene indicata una classe, e altrimenti restituisce i risultati della query.

Registra entrambe le classi come servizi: `QueryPaginator` riceve l'`ObjectMapperInterface` di Symfony per mappare gli elementi.

## Paginare con un cursore

`paginateByCursor()` accetta gli stessi argomenti, con un `CursorPagination`, e restituisce una `CursorPage`. Una pagina inizia dopo l'ultimo elemento della precedente: è veloce in fondo alla lista quanto sulla prima pagina, purché un indice segua l'ordinamento. Un cursore creato per un altro ordinamento viene rifiutato con un errore 400. Senza Ostrel, [`page()`](queries.md#paginare) dà le stesse pagine.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtrare

`QueryFilter::apply()` riceve gli stessi DTO di filtro del bridge Doctrine di Ostrel, con `#[FilterBy]`, e restituisce la query filtrata. Una proprietà senza valore viene ignorata, una lista diventa `= ANY(...)`, e gli operatori di testo ignorano maiuscole e minuscole. Il `field` di `#[FilterBy]` è un percorso di proprietà, come `author.name`.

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

Un oggetto annidato si applica al campo della sua proprietà:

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

## Limiti attuali

- Un numero fuori dai limiti della sua colonna, come 3.000.000.000 per un `INTEGER`, è un errore del database. Le colonne create da Eyrie contengono tutti gli interi di PHP.
