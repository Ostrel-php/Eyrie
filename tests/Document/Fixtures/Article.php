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
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\Version;
use MongoDB\BSON\ObjectId;

/** With a generated key and a version. */
#[Document(collection: 'articles')]
#[Index('author', 'title')]
#[Index('lines.sku')]
final class Article
{
    public ObjectId $id;
    #[Version]
    #[StoredAs('v')]
    public int $version;
    public ?string $subtitle = null;
    public ?Customer $author = null;
    public ?Address $place = null;
    /** @var list<string> */
    #[ListOf('string')]
    public array $tags = [];
    /** @var list<Line> */
    #[ListOf(Line::class)]
    public array $lines = [];
    public int $views = 0;
    public float $score = 0.0;

    public function __construct(#[Unique] public string $title)
    {
    }
}
