<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * A closure nested in a query closure, such as the predicate of `array_any()`. Its parameter is a new scope.
 *
 * @internal
 */
final readonly class Lambda implements Node
{
    public function __construct(public Node $body)
    {
    }
}
