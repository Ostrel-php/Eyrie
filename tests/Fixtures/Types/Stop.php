<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Types;

use Eyrie\Mapping\Entity;

#[Entity(table: 'stops')]
final class Stop
{
    public private(set) int $id;

    public function __construct(public Parcel $parcel, public string $city, public bool $done = false)
    {
    }
}
