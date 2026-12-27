<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * A new list built from others: `[...$a->tags, $tag]`.
 *
 * @internal
 */
final readonly class ListLiteral implements Node
{
    /** @param list<array{bool, Node}> $items whether each one is a list whose elements are added, and its value */
    public function __construct(public array $items)
    {
    }
}
