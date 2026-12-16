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
use Eyrie\Mapping\Version;

/** The quantity of an article in a basket: its primary key is made of both relations. */
#[Entity(table: 'basket_lines')]
final class Line
{
    #[Version]
    public private(set) int $version;

    public function __construct(
        #[PrimaryKey]
        public private(set) Basket $basket,
        #[PrimaryKey]
        public private(set) Article $article,
        public int $quantity,
    ) {
    }
}
