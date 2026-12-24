<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Upsert;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Unique;

#[Entity(table: 'upsert_products')]
final class Product
{
    public int $id;

    #[Generated('upper(name)')]
    public private(set) ?string $label;
    public ?string $note = null;

    public function __construct(
        #[Unique]
        public string $sku,
        public string $name,
        public int $stock = 0,
    ) {
    }
}
