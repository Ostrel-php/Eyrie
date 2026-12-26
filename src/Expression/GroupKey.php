<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * The key of a group: the first parameter of the result closure of groupBy(), or one of its values when it is an array.
 *
 * @internal
 */
final readonly class GroupKey implements Node
{
    public function __construct(public string|int|null $name = null)
    {
    }
}
