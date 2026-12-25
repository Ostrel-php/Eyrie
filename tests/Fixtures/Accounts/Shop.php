<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Accounts;

use Eyrie\Mapping\Entity;

#[Entity(table: 'bridge_shops')]
final class Shop
{
    public private(set) int $id;

    public function __construct(public string $name)
    {
    }
}
