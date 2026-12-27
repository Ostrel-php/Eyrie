<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;

#[Document(collection: 'customers')]
final class Customer
{
    public function __construct(public int $id, public string $name = 'Ada', public string $country = 'FR')
    {
    }
}
