<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Collections;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'collection_playlists')]
final class Playlist
{
    public private(set) int $id;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['position' => \SortDirection::Ascending])]
    public array $tracks;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['genre' => \SortDirection::Descending, 'title' => \SortDirection::Ascending])]
    public array $byGenre;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['genre' => \SortDirection::Ascending])]
    public array $byGenreAscending;

    /** @var list<Track> */
    #[ReferencedBy(Track::class, 'playlist', orderBy: ['length.seconds' => \SortDirection::Ascending])]
    public array $byLength;

    /** @var array<int, Track> */
    #[ReferencedBy(Track::class, 'playlist', indexBy: 'length.seconds')]
    public array $bySeconds;

    /** @var array<string, Track> */
    #[ReferencedBy(Track::class, 'playlist', indexBy: 'code')]
    public array $byCode;

    /** @var array<string, Track> */
    #[ReferencedBy(Track::class, 'playlist', indexBy: 'kind')]
    public array $byKind;

    /** @var array<string, Mood> */
    #[LinkedBy(Mood::class, table: 'collection_playlist_moods', orderBy: ['name' => \SortDirection::Descending], indexBy: 'name')]
    public array $moods;

    public function __construct(public string $name)
    {
    }
}
