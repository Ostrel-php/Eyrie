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

#[Entity(table: 'hidden_sections')]
final class Section
{
    public private(set) int $id;

    /** @var list<Post> */
    #[ReferencedBy(Post::class, 'section')]
    public array $posts;

    /** @param Section|null $administrativeSupervisingSection a long name: PostgreSQL cuts an alias after 63 bytes */
    public function __construct(public string $name, public bool $archived = false, public ?self $parent = null, public ?self $administrativeSupervisingSection = null)
    {
    }
}
