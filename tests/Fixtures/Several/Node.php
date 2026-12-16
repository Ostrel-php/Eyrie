<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Several;

use Eyrie\Mapping\Entity;

#[Entity(table: 'nodes')]
final class Node
{
    public private(set) int $id;

    public function __construct(public string $name, public ?self $next = null, ?int $id = null)
    {
        if (null !== $id) {
            $this->id = $id;
        }
    }
}
