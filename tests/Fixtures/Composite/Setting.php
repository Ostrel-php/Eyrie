<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Composite;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

#[Entity(table: 'settings')]
final class Setting
{
    public function __construct(
        #[PrimaryKey]
        public private(set) string $tenant,
        #[PrimaryKey]
        public private(set) string $name,
        public string $value,
    ) {
    }
}
