<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Upsert;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\Version;

#[Entity(table: 'upsert_stamps')]
final class Stamp
{
    public private(set) int $id;
    #[Version]
    public private(set) int $version;

    public function __construct(
        #[Unique]
        public string $code,
    ) {
    }
}
