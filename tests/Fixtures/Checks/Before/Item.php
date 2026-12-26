<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Checks\Before;

use Eyrie\Mapping\Check;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'checked_items', comment: 'What the shop sells')]
#[Check("label <> ''")]
final class Item
{
    public private(set) int $id;

    #[ForeignKey(comment: 'The item that it replaces')]
    public ?self $previous = null;

    public function __construct(
        #[Check('price >= 0')]
        #[Column(comment: 'In cents')]
        public int $price,
        public string $label = 'item',
        public ?int $discount = null,
    ) {
    }
}
