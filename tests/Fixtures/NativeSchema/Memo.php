<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\NativeSchema;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\SoftDelete;

/** An index declared on the date of deletion, with another column. */
#[Entity(table: 'memos')]
#[Index('deletedAt', 'title')]
final class Memo
{
    public int $id;
    public string $title;

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
}
