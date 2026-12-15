<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Entity;

use Eyrie\Mapping\Entity;

#[Entity(table: 'order_lines')]
final class OrderLine
{
    public private(set) int $id;

    public function __construct(
        public Order $order,
        public Product $product,
        public int $quantity,
        /** In cents. */
        public int $unitPrice,
    ) {
    }
}
