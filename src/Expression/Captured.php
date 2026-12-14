<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * Value computed in PHP at run time (captured variable, constant, local call...).
 *
 * @internal
 */
final readonly class Captured implements Node
{
    public function __construct(public int $slot)
    {
    }
}
