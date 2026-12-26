<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use App\Order;
use Eyrie\Database;
use Eyrie\FindsEntities;

final class OrderRepository
{
    /** @use FindsEntities<Order> */
    use FindsEntities;

    private const string ENTITY = Order::class;

    public function __construct(private readonly Database $db)
    {
    }
}
