<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\After;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Unique;

/** The products of Before: $title was renamed to $name, $stock removed, and the rest changed or added. */
#[Entity(table: 'products')]
#[Index('name', 'price')]
final class Product
{
    public private(set) int $id;
    public string $name;
    #[Column(type: 'TEXT'), Unique]
    public string $sku;
    public string $note;
    #[Column(type: 'decimal(10, 2)', default: '0')]
    public string $price;
    /** The sheet refers to its product too: each table has a foreign key to the other. */
    public ?Sheet $sheet;
}
