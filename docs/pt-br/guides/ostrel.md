---
title: Ostrel
description: Pagine, filtre e ordene as listas de uma API Ostrel com consultas do Eyrie.
source_blob: dffc18d25b20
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

## Limitações atuais

- A paginação por cursor ainda não é suportada.
- Objetos de filtro aninhados ainda não são suportados.
