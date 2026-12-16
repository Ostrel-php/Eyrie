<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\MysqlCode;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Trigger;

/** Its total is computed by a trigger. */
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_total')]
final class Line
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}
