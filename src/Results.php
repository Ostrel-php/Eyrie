<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Document\DocumentQuery;

/**
 * The results of a page, and the number of results of the query without its limits: `count($results)` runs a COUNT, and
 * `foreach` loads the page.
 *
 * @template T
 *
 * @implements \IteratorAggregate<int, T>
 */
final class Results implements \Countable, \IteratorAggregate
{
    /** @var list<T>|null */
    private ?array $items = null;
    /** @var non-negative-int|null */
    private ?int $count = null;

    /**
     * The results of a query, whose limits are given apart.
     *
     * @param Query<*, T>|DocumentQuery<*, T> $query  without skip() nor take()
     * @param int      $offset the number of results before the page
     * @param int|null $limit  the size of the page, null for all the results
     */
    public function __construct(private readonly Query|DocumentQuery $query, private readonly int $offset = 0, private readonly ?int $limit = null)
    {
    }

    /**
     * The number of results of the query, in all the pages.
     *
     * @return non-negative-int
     */
    public function count(): int
    {
        return $this->count ??= max(0, $this->query->count());
    }

    /**
     * The results of the page, loaded once.
     *
     * @return \ArrayIterator<int, T>
     */
    public function getIterator(): \ArrayIterator
    {
        if (null === $this->items) {
            $query = 0 === $this->offset ? $this->query : $this->query->skip($this->offset);
            $this->items = (null === $this->limit ? $query : $query->take($this->limit))->toList();
        }

        return new \ArrayIterator($this->items);
    }
}
