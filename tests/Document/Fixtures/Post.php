<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;

#[Document(collection: 'posts')]
final class Post
{
    /** @param list<Topic> $topics */
    public function __construct(
        public int $id,
        public string $title,
        #[StoredAs('by')]
        public Author $author,
        public int $rank = 0,
        public ?Author $reviewer = null,
        #[ListOf(Topic::class)]
        public array $topics = [],
    ) {
    }
}
