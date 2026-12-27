<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures\Indexed;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Unique;
use Eyrie\Tests\Document\Fixtures\Line;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'accounts')]
#[Index('createdAt', 'id')]
#[Index('lines.sku')]
#[Unique('team', 'alias')]
final class Account
{
    public ObjectId $id;
    /** @var list<Line> */
    #[ListOf(Line::class)]
    public array $lines = [];

    public function __construct(
        #[Unique]
        public string $email,
        #[Unique]
        public ?string $phone = null,
        public int $team = 1,
        public ?string $alias = null,
        #[StoredAs('created')]
        public ?\DateTimeImmutable $createdAt = null,
    ) {
    }
}
