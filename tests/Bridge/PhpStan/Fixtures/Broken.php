<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpStan\Fixtures;

use Eyrie\Mapping\Entity;

/** An entity with a property that cannot be stored. */
#[Entity]
final class Broken
{
    public private(set) int $id;
    public \Iterator $rows;
}
