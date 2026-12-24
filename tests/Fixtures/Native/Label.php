<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Native;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;

#[Entity(table: 'native_labels')]
#[Unique('shop', 'name')]
final class Label
{
    public private(set) int $id;

    #[Tenant]
    public Shop $shop;

    public function __construct(public string $name, public string $color = '')
    {
    }
}
