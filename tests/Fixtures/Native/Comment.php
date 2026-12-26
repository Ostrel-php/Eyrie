<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Native;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

/** A tenant given by a column. */
#[Entity(table: 'native_comments')]
final class Comment
{
    public private(set) int $id;

    #[Tenant]
    public int $shopId;

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;

    public ?Article $about = null;

    public function __construct(public Article $article, public string $body)
    {
    }
}
