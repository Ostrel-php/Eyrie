<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\Dto;

use Shop\OrderStatus;

final readonly class OrderListItem
{
    public string $placedAt;

    public function __construct(public int $id, public OrderStatus $status, \DateTimeImmutable $placedAt, public int $total, public int $lines)
    {
        $this->placedAt = $placedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
