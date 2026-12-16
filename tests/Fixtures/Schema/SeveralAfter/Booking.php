<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\SeveralAfter;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

#[Entity(table: 'bookings')]
final class Booking
{
    #[PrimaryKey]
    public int $room;
    #[PrimaryKey]
    public int $day;
    public ?Guest $guest;
}
