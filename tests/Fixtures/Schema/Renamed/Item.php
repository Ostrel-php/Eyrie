<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\Renamed;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

/** The products of Before, renamed to items, with one more property. */
#[Entity(table: 'items')]
final class Item
{
    public private(set) int $id;
    public string $title;
    #[Column(type: 'VARCHAR(20)')]
    public string $sku;
    public int $stock;
    public ?string $note;
    public ?int $weight;
}
