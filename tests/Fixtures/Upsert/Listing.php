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

/** Two unique keys. */
#[Entity(table: 'upsert_listings')]
final class Listing
{
    public private(set) int $id;

    public function __construct(
        #[Unique]
        public string $code,
        #[Unique]
        public string $slug,
    ) {
    }
}
