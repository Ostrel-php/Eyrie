<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpStan\Fixtures;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

/** An entity whose attribute has an argument that does not exist. */
#[Entity]
final class Misspelled
{
    public private(set) int $id;
    #[Column(colunm: 'label')]
    public string $name;
}
