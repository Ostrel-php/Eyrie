<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Filters;

use App\Order;
use Eyrie\Filter;

final readonly class LargeOrders implements Filter
{
    public function __construct(private int $minimum)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Order::class => fn (Order $o) => $o->amount >= $this->minimum,
            default => null,
        };
    }
}
