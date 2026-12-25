---
title: Ostrel
description: Pagine, filtre e ordene as listas de uma API Ostrel com consultas do Eyrie.
source_blob: e4243655f027
---

O [Ostrel][ostrel] é um framework de APIs construído sobre o Symfony. Suas listas recebem um `Pagination`, um `Sort` e um DTO de filtro, e retornam uma `Page`. O Eyrie fornece para as suas consultas os mesmos serviços que a bridge Doctrine do Ostrel fornece para um `QueryBuilder`.

As classes `Page` e `CursorPage` desta página são as classes do Ostrel, em `Ostrel\Pagination`. Elas não são a `Eyrie\Page`, que [`Query::page()`](queries.md#paginação) retorna sem o Ostrel.

## Registrando os serviços

`QueryPaginator` e `QueryFilter` não são registrados pelo bundle do Eyrie: declare-os nos seus serviços. `QueryPaginator` recebe o `ObjectMapperInterface` do Symfony por autowiring, para mapear os itens para um DTO.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

## Paginando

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

- ordena pelos campos do `Sort`, depois da ordenação da consulta, e em seguida pela chave primária, para que as páginas não se sobreponham;
- lê os campos ordenados como propriedades da entidade; `sortFields` indica o caminho dos outros, como `author.name`;
- conta as linhas para o total da `Page`, a menos que `count: false`;
- mapeia os itens para um DTO com o ObjectMapper do Symfony quando uma classe é informada e, caso contrário, retorna os resultados da consulta.

Com uma classe `$map`, `QueryPaginator` lança `Eyrie\Exception\LogicException` ("Mapping the items needs the ObjectMapper of Symfony") quando foi criado sem um ObjectMapper, e ("Only objects can be mapped") quando a consulta seleciona valores que não são objetos, como `select(fn(Book $b) => $b->title)`. Veja a [referência da API](../api/bridges.md#paginate).

## Paginando por cursor

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // the cursor and the size requested by the client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` recebe os mesmos argumentos que `paginate()`, exceto `count`: uma página por cursor não tem total. Ele retorna uma `CursorPage`, com os cursores da próxima página e da anterior. Uma página começa depois do último item da anterior: ela é tão rápida longe na lista quanto na primeira página, desde que um índice siga a ordenação. Um cursor malformado, ou criado para outra ordenação, lança a `InvalidPaginationException` do Ostrel, um erro 400 para o cliente. Sem o Ostrel, [`page()`](queries.md#paginação) fornece as mesmas páginas.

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

## Filtrando

`QueryFilter::apply()` recebe os mesmos DTOs de filtro que a bridge Doctrine do Ostrel, com `#[FilterBy]`, e retorna a consulta filtrada. Uma propriedade `null`, uma lista vazia, ou um texto vazio para um operador de texto é ignorado. Uma lista com o operador `Equal` se torna uma condição `IN`; uma lista com outro operador lança `Eyrie\Exception\LogicException`. Os operadores de texto, `Contains` e `StartsWith`, ignoram maiúsculas e minúsculas. O `field` de `#[FilterBy]` é um caminho de propriedades, como `author.name`.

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

Um objeto aninhado se aplica ao campo da sua propriedade:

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

## Limitações atuais

- **Os valores dos filtros não são verificados em relação aos limites da sua coluna.** A bridge Doctrine do Ostrel recusa um número grande demais para a sua coluna antes da consulta. `QueryFilter` não faz isso: um valor de filtro como 3.000.000.000 em uma coluna `INTEGER` chega ao banco de dados, que lança uma `\PDOException`, um erro 500 em vez de um 400. As colunas que o Eyrie cria para um `int` contêm todos os inteiros do PHP: apenas as colunas criadas por outra ferramenta são afetadas. Valide você mesmo os limites de uma propriedade de filtro desse tipo quando necessário.

[ostrel]: https://github.com/Ostrel-php/ostrel
