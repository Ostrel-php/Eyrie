<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/**
 * A page of `Query::page()` or `DocumentQuery::page()`. Its cursors lead to the next and previous pages, null at the ends of the results.
 *
 * @template-covariant T
 */
final readonly class Page
{
    /**
     * Created by Query::page(). Public, so that a test of an application can build a page.
     *
     * @param list<T>     $items    the results of the page, in the order of the query
     * @param string|null $next     the cursor of the next page, to give to page(); null on the last page
     * @param string|null $previous the cursor of the previous page; null on the first page
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?string $previous,
    ) {
    }
}
