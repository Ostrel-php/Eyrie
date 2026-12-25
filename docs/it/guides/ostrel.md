---
title: Ostrel
description: Paginare, filtrare e ordinare le liste di un'API Ostrel con le query di Eyrie.
source_blob: e4243655f027
---

[Ostrel][ostrel] è un framework per API basato su Symfony. Le sue liste ricevono una `Pagination`, un `Sort` e un DTO di filtro, e restituiscono una `Page`. Eyrie fornisce per le sue query gli stessi servizi che il bridge Doctrine di Ostrel fornisce per un `QueryBuilder`.

Le classi `Page` e `CursorPage` di questa pagina sono le classi di Ostrel, in `Ostrel\Pagination`. Non sono `Eyrie\Page`, che [`Query::page()`](queries.md#paginare) restituisce senza Ostrel.

## Registrare i servizi

`QueryPaginator` e `QueryFilter` non vengono registrati dal bundle di Eyrie: dichiarali nei tuoi servizi. `QueryPaginator` riceve l'`ObjectMapperInterface` di Symfony tramite autowiring, per mappare gli elementi su un DTO.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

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

- ordina per i campi del `Sort`, dopo l'ordinamento della query, poi per chiave primaria, in modo che le pagine non si sovrappongano;
- legge i campi ordinati come proprietà dell'entità; `sortFields` fornisce il percorso degli altri, come `author.name`;
- conta le righe per il totale della `Page`, a meno di `count: false`;
- mappa gli elementi su un DTO con l'ObjectMapper di Symfony quando viene fornita una classe, e altrimenti restituisce i risultati della query.

Con una classe `$map`, `QueryPaginator` lancia `Eyrie\Exception\LogicException` ("Mapping the items needs the ObjectMapper of Symfony") quando è stato creato senza ObjectMapper, e ("Only objects can be mapped") quando la query seleziona valori che non sono oggetti, come `select(fn(Book $b) => $b->title)`. Vedi il [riferimento dell'API](../api/bridges.md#paginate).

## Paginare con un cursore

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // the cursor and the size requested by the client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` riceve gli stessi argomenti di `paginate()`, a parte `count`: una pagina con cursore non ha totale. Restituisce una `CursorPage`, con i cursori della pagina successiva e di quella precedente. Una pagina inizia dopo l'ultimo elemento della precedente: è veloce in fondo alla lista quanto sulla prima pagina, a condizione che un indice segua l'ordinamento. Un cursore malformato, o costruito per un altro ordinamento, lancia la `InvalidPaginationException` di Ostrel, un errore 400 per il client. Senza Ostrel, [`page()`](queries.md#paginare) fornisce le stesse pagine.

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

## Filtrare

`QueryFilter::apply()` riceve gli stessi DTO di filtro del bridge Doctrine di Ostrel, con `#[FilterBy]`, e restituisce la query filtrata. Una proprietà `null`, una lista vuota o un testo vuoto per un operatore di testo vengono ignorati. Una lista con l'operatore `Equal` diventa una condizione `IN`; una lista con un altro operatore lancia `Eyrie\Exception\LogicException`. Gli operatori di testo, `Contains` e `StartsWith`, ignorano le maiuscole. Il `field` di `#[FilterBy]` è un percorso di proprietà, come `author.name`.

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

- **I valori dei filtri non vengono verificati rispetto all'intervallo della loro colonna.** Il bridge Doctrine di Ostrel rifiuta un numero troppo grande per la sua colonna prima della query. `QueryFilter` no: un valore di filtro come 3.000.000.000 su una colonna `INTEGER` raggiunge il database, che lancia una `\PDOException`, un errore 500 invece di un 400. Le colonne che Eyrie crea per un `int` contengono qualsiasi intero PHP: sono interessate solo le colonne create da un altro strumento. Valida tu l'intervallo di una tale proprietà di filtro quando necessario.

[ostrel]: https://github.com/Ostrel-php/ostrel
