<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Checks\After;

use Eyrie\Mapping\Check;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'checked_items', comment: "What the shop\nsells")]
#[Check('discount IS NULL
    OR discount < price')]
final class Item
{
    public private(set) int $id;

    #[ForeignKey(comment: 'The item that it replaces')]
    public ?self $previous = null;

    #[Check("state IN ('new', 'sold; gone')")]
    #[Column(type: 'VARCHAR(20)', default: "'new'")]
    public string $state = 'new';

    public function __construct(
        #[Check('price > 0')]
        #[Column(comment: 'The shop\'s price, in cents \ euros')]
        public int $price,
        public string $label = 'item',
        public ?int $discount = null,
    ) {
    }
}
