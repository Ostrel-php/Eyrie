<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * `array_any()` or `array_all()` on a list of values: the condition is rendered for each element.
 *
 * @internal
 */
final readonly class Each implements Node
{
    /**
     * @param 'any'|'all' $function
     * @param int         $slot     the values captured by the condition, for each element
     */
    public function __construct(public string $function, public int $slot, public Node $condition)
    {
    }
}
