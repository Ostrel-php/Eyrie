<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Code\After;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Trigger;

/** The same as Before, with another condition, another expression, and without its log. */
#[Entity(table: 'lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total', when: 'NEW.quantity > 0')]
final class Line
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    #[Generated('lower(label)')]
    public private(set) string $code;

    public function __construct(public string $label, public int $price, public int $quantity)
    {
    }
}
