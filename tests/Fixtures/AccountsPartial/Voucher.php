<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\AccountsPartial;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Unique;

/** A unique key that leaves the deleted rows out: MySQL and MariaDB have none. */
#[Entity(table: 'bridge_vouchers')]
#[Unique('code', where: 'deleted_at IS NULL')]
final class Voucher
{
    public private(set) int $id;

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(public string $code)
    {
    }
}
