<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\SeveralAfter;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;
use Eyrie\Tests\Fixtures\Several\Money;

#[Entity(table: 'guests')]
final class Guest
{
    public int $id;
    public ?Booking $booking;
    #[Unique]
    public ?Money $deposit;
}
