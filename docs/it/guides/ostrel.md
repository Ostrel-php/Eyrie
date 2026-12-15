---
title: Ostrel
description: Pagina, filtra e ordina le liste di un'API Ostrel con le query di Eyrie.
source_blob: dffc18d25b20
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

## Limiti attuali

- La paginazione a cursore non è ancora supportata.
- Gli oggetti filtro annidati non sono ancora supportati.
