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
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;

#[Entity(table: 'customers')]
final class Customer
{
    public private(set) int $id;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public array $orders;

    public function __construct(
        #[Unique]
        public string $email,
        public string $name,
        public ?string $phone,
        #[Column(type: 'TIMESTAMPTZ(0)')]
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
