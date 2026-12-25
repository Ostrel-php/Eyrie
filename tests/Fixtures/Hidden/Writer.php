<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Hidden;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'hidden_writers')]
final class Writer
{
    public private(set) int $id;

    /** @var list<Post> */
    #[ReferencedBy(Post::class, 'writer')]
    public array $posts;

    public function __construct(public string $name, public bool $blocked = false, public ?Section $section = null)
    {
    }
}
