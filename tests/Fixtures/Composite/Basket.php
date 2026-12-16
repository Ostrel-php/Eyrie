<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Composite;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'baskets')]
final class Basket
{
    public private(set) int $id;

    /** @var list<Line> */
    #[ReferencedBy(Line::class, 'basket')]
    public array $lines;

    #[ReferencedBy(Delivery::class, 'basket')]
    public ?Delivery $delivery;

    public function __construct(public string $label)
    {
    }
}
