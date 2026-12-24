<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Native;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;

/** A tenant given by a relation. */
#[Entity(table: 'native_articles')]
#[Unique('shop', 'slug')]
final class Article
{
    public private(set) int $id;

    #[Tenant]
    public Shop $shop;

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;

    /** @var list<Comment> */
    #[ReferencedBy(Comment::class, 'article')]
    public array $comments;

    /** @var list<Label> */
    #[LinkedBy(Label::class, table: 'native_article_labels')]
    public array $labels;

    public function __construct(public string $slug, public string $title = '')
    {
    }
}
