<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Checks\Recommented;

use Eyrie\Mapping\Check;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;

#[Entity(table: 'checked_items', comment: 'Ångström, хорошо')]
#[Check("label <> 'Å х'")]
#[Index('total')]
final class Item
{
    public private(set) int $id;

    #[Generated('price * 4')]
    #[Column(comment: 'Without tax')]
    public private(set) int $total;

    public function __construct(
        public int $price,
        public string $label = 'item',
    ) {
    }
}
