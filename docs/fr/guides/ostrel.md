---
title: Ostrel
description: Paginer, filtrer et trier les listes d'une API Ostrel avec des requêtes Eyrie.
source_blob: fa0faf609944
---

[Ostrel](https://github.com/Ostrel-php/ostrel) est un framework d'API construit sur Symfony. Ses listes reçoivent une `Pagination`, un `Sort` et un DTO de filtre, et retournent une `Page`. Eyrie fournit pour ses requêtes les mêmes services que le bridge Doctrine d'Ostrel pour un `QueryBuilder`.

## Paginer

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

`QueryPaginator::paginate()` :

- trie selon les champs du `Sort`, après l'ordre de la requête, puis par clé primaire, pour que les pages ne se chevauchent pas ;
- lit les champs triés comme des propriétés de l'entité ; `sortFields` donne le chemin des autres, comme `author.name` ;
- compte les lignes pour le total de la `Page`, sauf avec `count: false` ;
- mappe les éléments vers un DTO avec l'ObjectMapper de Symfony quand une classe est donnée, et retourne sinon les résultats de la requête.

Enregistrez les deux classes comme services : `QueryPaginator` prend l'`ObjectMapperInterface` de Symfony pour mapper les éléments.

## Paginer par curseur

`paginateByCursor()` prend les mêmes arguments, avec un `CursorPagination`, et retourne une `CursorPage`. Une page commence après le dernier élément de la précédente : elle est aussi rapide loin dans la liste que sur la première page, à condition qu'un index suive le tri. Un curseur construit pour un autre tri est refusé par une erreur 400. Sans Ostrel, [`page()`](queries.md#paginer) donne les mêmes pages.

```php
#[GetList('/events', sortable: ['date'], defaultSort: '-date')]
public function list(CursorPagination $pagination, Sort $sort): CursorPage
{
    return $this->queryPaginator->paginateByCursor($this->db->from(Event::class), $pagination, $sort);
}
```

## Filtrer

`QueryFilter::apply()` prend les mêmes DTO de filtre que le bridge Doctrine d'Ostrel, avec `#[FilterBy]`, et retourne la requête filtrée. Une propriété sans valeur est ignorée, une liste devient `= ANY(...)`, et les opérateurs de texte ignorent la casse. Le `field` de `#[FilterBy]` est un chemin de propriétés, comme `author.name`.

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

Un objet imbriqué s'applique au champ de sa propriété :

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

## Limites actuelles

- Un nombre hors des limites de sa colonne, comme 3 000 000 000 pour un `INTEGER`, est une erreur de la base de données. Les colonnes créées par Eyrie contiennent tous les entiers de PHP.
