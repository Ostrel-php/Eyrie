<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Ostrel;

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
     * @param Query<E, R>           $query
     * @param class-string<T>|null  $map        output DTO of the items, mapped with the ObjectMapper; the results of the query when null
     * @param array<string, string> $sortFields paths of sorted fields that are not properties of the entity, such as ['author' => 'author.name']
     * @param bool                  $count      whether to count the items
     *
     * @return ($map is null ? Page<R> : Page<T>)
     */
    public function paginate(Query $query, Pagination $pagination, ?Sort $sort = null, ?string $map = null, array $sortFields = [], bool $count = true): Page
    {
        $total = $count ? $query->count() : null;
        $items = self::sort($query, $sort, $sortFields)->skip($pagination->offset())->take($pagination->limit())->toList();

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
     * @param Query<E, R>           $query
     * @param class-string<T>|null  $map        as in paginate()
     * @param array<string, string> $sortFields as in paginate()
     *
     * @return ($map is null ? CursorPage<R> : CursorPage<T>)
     */
    public function paginateByCursor(Query $query, CursorPagination $pagination, ?Sort $sort = null, ?string $map = null, array $sortFields = []): CursorPage
    {
        $query = self::sort($query, $sort, $sortFields);
        $order = $query->orderSignature();
        $position = null;
        $backward = false;
        if (null !== $pagination->cursor) {
            $decoded = json_decode(base64_decode(strtr($pagination->cursor, '-_', '+/'), true) ?: 'null', true, 3);
            $position = \is_array($decoded) ? $decoded['position'] ?? null : null;
            if (!\is_array($decoded) || ($decoded['order'] ?? null) !== $order || !\is_array($position) || !array_is_list($position)
                || array_any($position, static fn (mixed $value) => null !== $value && !\is_scalar($value))) {
                throw self::invalidCursor();
            }
            /** @var list<int|float|string|bool|null> $position checked above */
            $backward = true === ($decoded['backward'] ?? null);
        }
        try {
            $page = $query->window($position, $backward, $pagination->itemsPerPage);
        } catch (\InvalidArgumentException $e) {
            throw self::invalidCursor($e);
        }
        ['items' => $items, 'more' => $more] = $page;
        // the page that led to this one exists in the other direction
        $next = [] !== $items && ($backward || $more) ? self::cursor($order, $page['last'], false) : null;
        $previous = [] !== $items && ($backward ? $more : null !== $position) ? self::cursor($order, $page['first'], true) : null;

        return null === $map ? new CursorPage($items, $pagination, $next, $previous) : new CursorPage($this->map($items, $map), $pagination, $next, $previous);
    }

    /** @param list<int|float|string|bool|null> $position */
    private static function cursor(string $order, array $position, bool $backward): string
    {
        return rtrim(strtr(base64_encode(json_encode(['order' => $order, 'position' => $position, 'backward' => $backward], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)), '+/', '-_'), '=');
    }

    private static function invalidCursor(?\Throwable $previous = null): InvalidPaginationException
    {
        return new InvalidPaginationException('The cursor is invalid, or was built for another sort.', $previous);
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
        $mapper = $this->objectMapper ?? throw new \LogicException('Mapping the items needs the ObjectMapper of Symfony');

        return array_map(static fn (mixed $item) => \is_object($item) ? $mapper->map($item, $map) : throw new \LogicException('Only objects can be mapped'), $items);
    }
}
