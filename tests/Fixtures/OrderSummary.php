<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

/** A result of groupBy(): some values come from PHP, one is computed by the constructor. */
final readonly class OrderSummary
{
    public string $label;

    public function __construct(public string $user, public int $orders, public int $total, public ?\DateTimeImmutable $last = null, public string $source = '')
    {
        $this->label = "$user: $total";
    }
}
