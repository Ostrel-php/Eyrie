<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Accounts;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

/** A primary key of two columns, one of them a relation. */
#[Entity(table: 'bridge_seats')]
final class Seat
{
    public function __construct(#[PrimaryKey] public Account $account, #[PrimaryKey] public int $number, public string $room)
    {
    }
}
