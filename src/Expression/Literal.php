<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * Constant that is safe to inline: null, bool, int, float.
 *
 * @internal
 */
final readonly class Literal implements Node
{
    public function __construct(public bool|int|float|string|null $value)
    {
    }
}
