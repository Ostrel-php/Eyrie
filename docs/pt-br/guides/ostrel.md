---
title: Ostrel
description: Pagine, filtre e ordene as listas de uma API Ostrel com consultas do Eyrie.
source_blob: fa0faf609944
---

O [Ostrel](https://github.com/Ostrel-php/ostrel) é um framework de APIs construído sobre o Symfony. Suas listas recebem um `Pagination`, um `Sort` e um DTO de filtro, e retornam uma `Page`. O Eyrie fornece para as suas consultas os mesmos serviços que a bridge Doctrine do Ostrel fornece para um `QueryBuilder`.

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

`QueryPaginator::paginate()`:

- ordena pelos campos do `Sort`, depois da ordenação da consulta, e em seguida pela chave primária, para que as páginas não se sobreponham;
- lê os campos ordenados como propriedades da entidade; `sortFields` indica o caminho dos outros, como `author.name`;
- conta as linhas para o total da `Page`, a menos que `count: false`;
- mapeia os itens para um DTO com o ObjectMapper do Symfony quando uma classe é informada e, caso contrário, retorna os resultados da consulta.

Registre as duas classes como serviços: `QueryPaginator` recebe o `ObjectMapperInterface` do Symfony para mapear os itens.

## Paginando por cursor

`paginateByCursor()` recebe os mesmos argumentos, com um `CursorPagination`, e retorna uma `CursorPage`. Uma página começa depois do último item da anterior: ela é tão rápida no fim da lista quanto na primeira página, desde que um índice siga a ordenação. Um cursor criado para outra ordenação é recusado com um erro 400. Sem Ostrel, [`page()`](queries.md#paginação) dá as mesmas páginas.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtrando

`QueryFilter::apply()` recebe os mesmos DTOs de filtro que a bridge Doctrine do Ostrel, com `#[FilterBy]`, e retorna a consulta filtrada. Uma propriedade sem valor é ignorada, uma lista vira `= ANY(...)`, e os operadores de texto ignoram maiúsculas e minúsculas. O `field` de `#[FilterBy]` é um caminho de propriedades, como `author.name`.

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

- Um número fora dos limites da sua coluna, como 3.000.000.000 para um `INTEGER`, é um erro do banco de dados. As colunas que o Eyrie cria contêm todos os inteiros do PHP.
