<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\Declared;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Unique;

#[Entity(table: 'tickets')]
#[Index('city', 'state')]
#[Unique('city', 'seats')]
#[Index('state', where: "state <> 'closed'")]
final class Ticket
{
    public private(set) int $id;

    public function __construct(
        #[Unique]
        public string $number,
        #[Index]
        public string $city,
        #[Column(default: "'open'")]
        public string $state,
        #[Column(default: '1')]
        public int $seats,
    ) {
    }
}
