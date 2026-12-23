---
title: Ostrel
description: Pagina, filtra y ordena las listas de una API Ostrel con consultas de Eyrie.
source_blob: fa0faf609944
---

[Ostrel](https://github.com/Ostrel-php/ostrel) es un framework de API construido sobre Symfony. Sus listas reciben un `Pagination`, un `Sort` y un DTO de filtro, y devuelven una `Page`. Eyrie ofrece para sus consultas los mismos servicios que el bridge de Doctrine de Ostrel ofrece para un `QueryBuilder`.

## Paginar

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

- ordena por los campos del `Sort`, después del orden de la consulta, y luego por clave primaria, para que las páginas no se solapen;
- lee los campos ordenados como propiedades de la entidad; `sortFields` indica la ruta de los demás, como `author.name`;
- cuenta las filas para el total de la `Page`, salvo con `count: false`;
- convierte los elementos en un DTO con el ObjectMapper de Symfony cuando se indica una clase, y en caso contrario devuelve los resultados de la consulta.

Registra ambas clases como servicios: `QueryPaginator` recibe el `ObjectMapperInterface` de Symfony para convertir los elementos.

## Paginar por cursor

`paginateByCursor()` recibe los mismos argumentos, con un `CursorPagination`, y devuelve una `CursorPage`. Una página empieza después del último elemento de la anterior: es tan rápida al final de la lista como en la primera página, siempre que un índice siga la ordenación. Un cursor creado para otra ordenación se rechaza con un error 400. Sin Ostrel, [`page()`](queries.md#paginar) da las mismas páginas.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtrar

`QueryFilter::apply()` recibe los mismos DTO de filtro que el bridge de Doctrine de Ostrel, con `#[FilterBy]`, y devuelve la consulta filtrada. Una propiedad sin valor se ignora, una lista se convierte en `= ANY(...)`, y los operadores de texto no distinguen entre mayúsculas y minúsculas. El `field` de `#[FilterBy]` es una ruta de propiedades, como `author.name`.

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

Un objeto anidado se aplica al campo de su propiedad:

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

## Límites actuales

- Un número fuera de los límites de su columna, como 3 000 000 000 para un `INTEGER`, es un error de la base de datos. Las columnas que crea Eyrie contienen todos los enteros de PHP.
