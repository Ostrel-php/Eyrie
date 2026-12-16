<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Lite;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Unique;

#[Entity(table: 'places')]
final class Place
{
    public private(set) int $id;

    #[Generated('upper(name)')]
    public private(set) ?string $label;

    public function __construct(
        #[Unique]
        public string $name,
    ) {
    }
}
