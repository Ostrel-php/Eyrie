<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Documents;

use Eyrie\Document\Mapping\Document;
use Eyrie\Mapping\Unique;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;

    public function __construct(#[Unique] public string $email, public string $country)
    {
    }
}
