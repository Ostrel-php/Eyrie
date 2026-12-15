---
title: Ostrel
description: Pagina, filtra y ordena las listas de una API Ostrel con consultas de Eyrie.
source_blob: dffc18d25b20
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

## Límites actuales

- La paginación por cursor todavía no está soportada.
- Los objetos de filtro anidados todavía no están soportados.
