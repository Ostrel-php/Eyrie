<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\NotMapped;

/** A property without a column, of a type that cannot be stored. Its table is created by the test. */
#[Entity(table: 'drafts')]
final class Draft
{
    public private(set) int $id;

    #[NotMapped]
    public ?\Closure $onSave = null;

    public function __construct(public string $title)
    {
    }
}
