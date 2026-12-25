---
title: Ostrel
description: Paginer, filtrer et trier les listes d'une API Ostrel avec des requêtes Eyrie.
source_blob: e4243655f027
---

[Ostrel][ostrel] est un framework d'API construit sur Symfony. Ses listes reçoivent une `Pagination`, un `Sort` et un DTO de filtre, et retournent une `Page`. Eyrie fournit pour ses requêtes les mêmes services que ceux que le bridge Doctrine d'Ostrel fournit pour un `QueryBuilder`.

Les `Page` et `CursorPage` de cette page sont les classes d'Ostrel, dans `Ostrel\Pagination`. Ce ne sont pas des `Eyrie\Page`, que [`Query::page()`](queries.md#paginer) retourne sans Ostrel.

## Enregistrer les services

`QueryPaginator` et `QueryFilter` ne sont pas enregistrés par le bundle d'Eyrie : déclarez-les dans vos services. `QueryPaginator` reçoit l'`ObjectMapperInterface` de Symfony par autowiring, pour mapper les éléments vers un DTO.

```yaml
# config/services.yaml
services:
    _defaults:
        autowire: true

    Eyrie\Bridge\Ostrel\QueryFilter: ~
    Eyrie\Bridge\Ostrel\QueryPaginator: ~
```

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

```php
public function paginate(
    Query $query,                 // la requête de la liste, avec ses propres conditions et son tri
    Pagination $pagination,       // le numéro et la taille de page demandés par le client
    ?Sort $sort = null,           // le tri demandé par le client
    ?string $map = null,          // la classe du DTO de chaque élément ; null retourne les résultats de la requête
    array $sortFields = [],       // chemins des champs triés qui ne sont pas des propriétés, comme ['author' => 'author.name']
    bool $count = true,           // false : pas de requête COUNT, et pas de total dans la Page
): Page
```

`QueryPaginator::paginate()` :

- trie selon les champs du `Sort`, après le tri de la requête, puis par clé primaire, afin que les pages ne se chevauchent pas ;
- lit les champs triés comme des propriétés de l'entité ; `sortFields` donne le chemin des autres, comme `author.name` ;
- compte les lignes pour le total de la `Page`, sauf avec `count: false` ;
- mappe les éléments vers un DTO avec l'ObjectMapper de Symfony lorsqu'une classe est donnée, et retourne sinon les résultats de la requête.

Avec une classe `$map`, `QueryPaginator` lève `Eyrie\Exception\LogicException` (« Mapping the items needs the ObjectMapper of Symfony ») lorsqu'il a été créé sans ObjectMapper, et (« Only objects can be mapped ») lorsque la requête sélectionne des valeurs qui ne sont pas des objets, comme `select(fn(Book $b) => $b->title)`. Voir la [référence de l'API](../api/bridges.md#paginate).

## Paginer par curseur

```php
public function paginateByCursor(
    Query $query,
    CursorPagination $pagination, // le curseur et la taille demandés par le client
    ?Sort $sort = null,
    ?string $map = null,
    array $sortFields = [],
): CursorPage
```

`paginateByCursor()` prend les mêmes arguments que `paginate()`, à part `count` : une page par curseur n'a pas de total. Elle retourne une `CursorPage`, avec les curseurs des pages suivante et précédente. Une page commence après le dernier élément de la précédente : elle est aussi rapide loin dans la liste que sur la première page, à condition qu'un index suive le tri. Un curseur malformé, ou construit pour un autre tri, lève l'`InvalidPaginationException` d'Ostrel, une erreur 400 pour le client. Sans Ostrel, [`page()`](queries.md#paginer) donne les mêmes pages.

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

## Filtrer

`QueryFilter::apply()` prend les mêmes DTO de filtre que le bridge Doctrine d'Ostrel, avec `#[FilterBy]`, et retourne la requête filtrée. Une propriété qui vaut `null`, une liste vide, ou un texte vide pour un opérateur de texte est ignorée. Une liste avec l'opérateur `Equal` devient une condition `IN` ; une liste avec un autre opérateur lève `Eyrie\Exception\LogicException`. Les opérateurs de texte, `Contains` et `StartsWith`, ignorent la casse. Le `field` de `#[FilterBy]` est un chemin de propriétés, comme `author.name`.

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

- **Les valeurs des filtres ne sont pas vérifiées par rapport à la plage de leur colonne.** Le bridge Doctrine d'Ostrel refuse un nombre trop grand pour sa colonne avant la requête. `QueryFilter` ne le fait pas : une valeur de filtre comme 3 000 000 000 sur une colonne `INTEGER` atteint la base de données, qui lève une `\PDOException`, une erreur 500 au lieu d'une 400. Les colonnes qu'Eyrie crée pour un `int` contiennent tous les entiers PHP : seules les colonnes créées par un autre outil sont concernées. Validez vous-même la plage d'une telle propriété de filtre si nécessaire.

[ostrel]: https://github.com/Ostrel-php/ostrel
