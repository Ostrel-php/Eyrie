<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use Eyrie\Mapping\Entity;

/** An entity related to itself. Its table is created by the test. */
#[Entity(table: 'categories')]
final class Category
{
    public private(set) int $id;

    public function __construct(public string $name, public ?self $parent = null)
    {
    }
}
