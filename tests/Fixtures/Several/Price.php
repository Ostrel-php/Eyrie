<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Several;

use Eyrie\Mapping\ValueObject;

/** A value object made of others. */
#[ValueObject]
final readonly class Price
{
    public function __construct(public Money $net, public ?Money $vat = null)
    {
    }
}
