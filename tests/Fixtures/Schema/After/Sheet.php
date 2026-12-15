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
use Eyrie\Mapping\PrimaryKey;

#[Entity(table: 'sheets')]
final class Sheet
{
    #[PrimaryKey, Column(type: 'uuid', default: 'gen_random_uuid()')]
    public private(set) string $code;

    public function __construct(public Product $product, public string $text)
    {
    }
}
