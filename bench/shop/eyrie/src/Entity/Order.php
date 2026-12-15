<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Shop\OrderStatus;

#[Entity(table: 'orders')]
#[Index('customer', 'placedAt')]
#[Index('placedAt')]
final class Order
{
    public private(set) int $id;

    /** @var list<OrderLine> */
    #[ReferencedBy(OrderLine::class, 'order')]
    public array $lines;

    public function __construct(
        public Customer $customer,
        public OrderStatus $status,
        /** In cents. */
        public int $total,
        #[Column(type: 'TIMESTAMPTZ(0)')]
        public \DateTimeImmutable $placedAt,
    ) {
    }
}
