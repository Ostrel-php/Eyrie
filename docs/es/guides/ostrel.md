---
title: Ostrel
description: Pagina, filtra y ordena las listas de una API Ostrel con consultas de Eyrie.
source_blob: e4243655f027
---

[Ostrel][ostrel] es un framework de API construido sobre Symfony. Sus listas reciben una `Pagination`, un `Sort` y un DTO de filtro, y devuelven una `Page`. Eyrie proporciona para sus consultas los mismos servicios que el bridge de Doctrine de Ostrel proporciona para un `QueryBuilder`.

Las clases `Page` y `CursorPage` de esta página son las de Ostrel, en `Ostrel\Pagination`. No son `Eyrie\Page`, que [`Query::page()`](queries.md#paginar) devuelve sin Ostrel.

## Registrar los servicios

`QueryPaginator` y `QueryFilter` no los registra el bundle de Eyrie: decláralos en tus servicios. `QueryPaginator` recibe el `ObjectMapperInterface` de Symfony por autowiring, para mapear los elementos a un DTO.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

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

- ordena por los campos del `Sort`, después del orden de la consulta, y luego por clave primaria, para que las páginas no se solapen;
- lee los campos ordenados como propiedades de la entidad; `sortFields` da la ruta de los demás, como `author.name`;
- cuenta las filas para el total de la `Page`, salvo con `count: false`;
- mapea los elementos a un DTO con el ObjectMapper de Symfony cuando se indica una clase, y si no devuelve los resultados de la consulta.

Con una clase `$map`, `QueryPaginator` lanza `Eyrie\Exception\LogicException` ("Mapping the items needs the ObjectMapper of Symfony") cuando se creó sin ObjectMapper, y ("Only objects can be mapped") cuando la consulta selecciona valores que no son objetos, como `select(fn(Book $b) => $b->title)`. Consulta la [referencia de la API](../api/bridges.md#paginate).

## Paginar por cursor

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // the cursor and the size requested by the client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` recibe los mismos argumentos que `paginate()`, salvo `count`: una página por cursor no tiene total. Devuelve una `CursorPage`, con los cursores de las páginas siguiente y anterior. Una página empieza después del último elemento de la anterior: es igual de rápida lejos en la lista que en la primera página, siempre que un índice siga el orden. Un cursor mal formado, o construido para otro orden, lanza la `InvalidPaginationException` de Ostrel, un error 400 para el cliente. Sin Ostrel, [`page()`](queries.md#paginar) da las mismas páginas.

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

## Filtrar

`QueryFilter::apply()` recibe los mismos DTOs de filtro que el bridge de Doctrine de Ostrel, con `#[FilterBy]`, y devuelve la consulta filtrada. Una propiedad que es `null`, una lista vacía o un texto vacío para un operador de texto se ignora. Una lista con el operador `Equal` se convierte en una condición `IN`; una lista con otro operador lanza `Eyrie\Exception\LogicException`. Los operadores de texto, `Contains` y `StartsWith`, ignoran las mayúsculas. El `field` de `#[FilterBy]` es una ruta de propiedades, como `author.name`.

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

- **Los valores de los filtros no se comprueban frente al rango de su columna.** El bridge de Doctrine de Ostrel rechaza un número demasiado grande para su columna antes de la consulta. `QueryFilter` no lo hace: un valor de filtro como 3 000 000 000 sobre una columna `INTEGER` llega a la base de datos, que lanza una `\PDOException`, un error 500 en lugar de un 400. Las columnas que Eyrie crea para un `int` contienen cualquier entero de PHP: solo afecta a las columnas creadas por otra herramienta. Valida tú mismo el rango de una propiedad de filtro así cuando sea necesario.

[ostrel]: https://github.com/Ostrel-php/ostrel
