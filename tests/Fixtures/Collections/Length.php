<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Collections;

use Eyrie\Mapping\ValueObject;

#[ValueObject]
final readonly class Length
{
    public function __construct(public int $seconds, public bool $exact = true)
    {
    }
}
