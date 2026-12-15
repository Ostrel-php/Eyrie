<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\Dto;

final readonly class ReviewItem
{
    public string $createdAt;

    public function __construct(public string $customer, public int $rating, public ?string $comment, \DateTimeImmutable $createdAt)
    {
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
