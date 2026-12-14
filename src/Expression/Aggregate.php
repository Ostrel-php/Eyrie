<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * An aggregate over the rows of a group: `count($orders)` (no value), `array_sum(array_column($orders, 'amount'))`...
 *
 * @internal
 */
final readonly class Aggregate implements Node
{
    /** @param 'count'|'sum'|'min'|'max' $function */
    public function __construct(public string $function, public ?Node $value = null)
    {
    }
}
