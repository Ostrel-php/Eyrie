<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/**
 * A page of `Query::page()`. Its cursors lead to the next and previous pages, null at the ends of the results.
 *
 * @template-covariant T
 */
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public ?string $next,
        public ?string $previous,
    ) {
    }
}
