<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Documents\Doctrine;

use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

#[ODM\Document(collection: 'products')]
class Product
{
    #[ODM\Id]
    public string $id;

    #[ODM\Field]
    public string $sku;

    #[ODM\Field]
    public string $name;

    #[ODM\Field]
    public int $price;
}
