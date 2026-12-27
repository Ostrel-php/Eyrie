<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Unique;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'products')]
#[Unique('shop', 'sku')]
final class Product
{
    public ObjectId $id;

    public function __construct(public string $sku, #[StoredAs('p')] public ?int $price = null, public int $shop = 1)
    {
    }
}
