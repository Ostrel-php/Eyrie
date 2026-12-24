<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\UpsertPartial;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

/** A partial unique index: the email of a member that left can be used again. */
#[Entity(table: 'upsert_members')]
#[Unique('email', where: 'left_at IS NULL')]
final class Member
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public string $name,
        public ?\DateTimeImmutable $leftAt = null,
    ) {
    }
}
