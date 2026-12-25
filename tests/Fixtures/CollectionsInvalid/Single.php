<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\CollectionsInvalid;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Tests\Fixtures\Collections\Track;

#[Entity(table: 'invalid_singles')]
final class Single
{
    public int $id;

    #[ReferencedBy(Track::class, 'playlist', orderBy: ['position' => \SortDirection::Ascending])]
    public ?Track $track;
}
