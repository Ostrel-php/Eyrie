<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;
use Eyrie\Mapping\ReferencedBy;

#[Document(collection: 'authors')]
final class Author
{
    /** @var list<Post> */
    #[ReferencedBy(Post::class, 'author', orderBy: ['rank' => \SortDirection::Descending])]
    public array $posts;
    /** @var array<string, Post> */
    #[ReferencedBy(Post::class, 'author', indexBy: 'title')]
    public array $byTitle;
    #[ReferencedBy(Post::class, 'reviewer')]
    public ?Post $reviewed;
    /** @var list<Author> */
    #[ReferencedBy(Team::class, 'name')]
    public array $wrong;

    public function __construct(public int $id, public ?Team $team = null)
    {
    }
}
