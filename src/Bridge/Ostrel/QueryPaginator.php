<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Ostrel;

use Eyrie\Exception\InvalidCursorException;
use Eyrie\Exception\LogicException;
use Eyrie\Mapping\Metadata;
use Eyrie\Query;
use Ostrel\Pagination\CursorPage;
use Ostrel\Pagination\CursorPagination;
use Ostrel\Pagination\Exception\InvalidPaginationException;
use Ostrel\Pagination\Page;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;

/**
 * Paginates an Eyrie query for an Ostrel list route, as the Doctrine bridge of Ostrel does for a QueryBuilder.
 */
final readonly class QueryPaginator
{
    /**
     * Declare it as a service of the application: the bundle does not register it.
     *
     * @param ObjectMapperInterface|null $objectMapper maps the items to the DTO given as `$map`, which needs it
     */
    public function __construct(private ?ObjectMapperInterface $objectMapper = null)
    {
    }

    /**
     * The sort of the client comes after the order of the query, and ends with the primary key: pages do not
     * overlap when sorted values are equal.
     *
     * @template E of object
     * @template R
     * @template T of object
     *
     * @param Query<E, R>           $query      the query of the list, with its own conditions and order
     * @param Pagination            $pagination the page number and size requested by the client
     * @param Sort|null             $sort       the sort requested by the client
     * @param class-string<T>|null  $map        output DTO of the items, mapped with the ObjectMapper; the results of the query when null
     * @param array<string, string> $sortFields paths of sorted fields that are not properties of the entity, such as ['author' => 'author.name']
     * @param bool                  $count      whether to count the items
     *
     * @return ($map is null ? Page<R> : Page<T>)
     */
    public function paginate(Query $query, Pagination $pagination, ?Sort $sort = null, ?string $map = null, array $sortFields = [], bool $count = true): Page
    {
        $query = self::sort($query, $sort, $sortFields); // counted with its sort, which reads other entities
        $total = $count ? $query->count() : null;
        $items = $query->skip($pagination->offset())->take($pagination->limit())->toList();

        return null === $map ? new Page($items, $pagination, $total) : new Page($this->map($items, $map), $pagination, $total);
    }

    /**
     * Same as paginate(), with a cursor instead of a page number: the page starts after the item that the cursor points
     * at, which the database finds in an index, however far it is. The cursor also records the order of the query: one
     * built for another sort is refused, instead of giving a wrong page.
     *
     * @template E of object
     * @template R
     * @template T of object
     *
     * @param Query<E, R>           $query      the query of the list, with its own conditions and order
     * @param CursorPagination      $pagination the cursor and size requested by the client
     * @param Sort|null             $sort       the sort requested by the client
     * @param class-string<T>|null  $map        as in paginate()
     * @param array<string, string> $sortFields as in paginate()
     *
     * @return ($map is null ? CursorPage<R> : CursorPage<T>)
     */
    public function paginateByCursor(Query $query, CursorPagination $pagination, ?Sort $sort = null, ?string $map = null, array $sortFields = []): CursorPage
    {
        try {
            $page = self::sort($query, $sort, $sortFields)->page($pagination->itemsPerPage, $pagination->cursor);
        } catch (InvalidCursorException $e) {
            throw new InvalidPaginationException($e->getMessage(), $e);
        }

        return null === $map ? new CursorPage($page->items, $pagination, $page->next, $page->previous) : new CursorPage($this->map($page->items, $map), $pagination, $page->next, $page->previous);
    }

    /**
     * @template E of object
     * @template R
     *
     * @param Query<E, R>           $query
     * @param array<string, string> $sortFields
     *
     * @return Query<E, R>
     */
    private static function sort(Query $query, ?Sort $sort, array $sortFields): Query
    {
        $sorted = [];
        foreach ($sort ?? [] as $field) {
            $path = $sortFields[$field->field] ?? $field->field;
            $query = $query->orderByPath($path, $field->direction);
            $sorted[] = $path;
        }
        // also done by Query::page(), but here after the sort of the client only: the cursors already given stay valid
        foreach (array_diff(array_keys(Metadata::for($query->entity())->keyColumns()), $sorted) as $key) {
            $query = $query->orderByPath($key);
        }

        return $query;
    }

    /**
     * @template T of object
     *
     * @param list<mixed>     $items
     * @param class-string<T> $map
     *
     * @return list<T>
     */
    private function map(array $items, string $map): array
    {
        $mapper = $this->objectMapper ?? throw new LogicException('Mapping the items needs the ObjectMapper of Symfony');

        return array_map(static fn (mixed $item) => \is_object($item) ? $mapper->map($item, $map) : throw new LogicException('Only objects can be mapped'), $items);
    }
}
