<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Collections;

use Eyrie\Mapping\Entity;

#[Entity(table: 'collection_tracks')]
final class Track
{
    public private(set) int $id;

    public function __construct(
        public Playlist $playlist,
        public int $position,
        public string $title,
        public string $code,
        public TrackKind $kind,
        public ?string $genre = null,
        public Length $length = new Length(0),
    ) {
    }
}
