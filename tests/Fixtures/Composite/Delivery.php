<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Composite;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

/** Its primary key is the one of its basket. */
#[Entity(table: 'deliveries')]
final class Delivery
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Basket $basket,
        public string $address,
    ) {
    }
}
