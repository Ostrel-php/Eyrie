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

#[Entity(table: 'invalid_albums')]
final class Album
{
    public int $id;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['rank' => \SortDirection::Ascending])]
    public array $byUnknown;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['playlist' => \SortDirection::Ascending])]
    public array $byRelation;

    /** @var array<string, Track> */
    #[ReferencedBy(Track::class, 'playlist', indexBy: 'genre')]
    public array $byNullable;

    /** @var array<string, Track> */
    #[ReferencedBy(Track::class, 'playlist', indexBy: 'playlist')]
    public array $byEntity;
}
