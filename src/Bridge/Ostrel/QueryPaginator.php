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
        $sorted = false;
        $id = Metadata::for($query->entity())->id;
        foreach ($sort ?? [] as $field) {
            $path = $sortFields[$field->field] ?? $field->field;
            $query = $query->orderByPath($path, $field->direction);
            $sorted = $sorted || $path === $id;
        }
        if (!$sorted) {
            $query = $query->orderByPath($id);
        }
        $items = $query->skip($pagination->offset())->take($pagination->limit())->toList();
        if (null === $map) {
            return new Page($items, $pagination, $total);
        }
        $mapper = $this->objectMapper ?? throw new \LogicException('Mapping the items needs the ObjectMapper of Symfony');

        return new Page(array_map(static fn (mixed $item) => \is_object($item) ? $mapper->map($item, $map) : throw new \LogicException('Only objects can be mapped'), $items), $pagination, $total);
    }
}
