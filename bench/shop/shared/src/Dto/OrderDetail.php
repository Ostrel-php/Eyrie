<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\Dto;

use Shop\OrderStatus;

final readonly class OrderDetail
{
    public string $placedAt;

    /** @param list<OrderLineItem> $lines */
    public function __construct(
        public int $id,
        public OrderStatus $status,
        \DateTimeImmutable $placedAt,
        public string $customer,
        public int $total,
        public array $lines,
    ) {
        $this->placedAt = $placedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
