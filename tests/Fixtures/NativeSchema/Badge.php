<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\NativeSchema;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;

/** A unique key without the tenant. */
#[Entity(table: 'badges')]
final class Badge
{
    public int $id;

    #[Tenant]
    public int $shopId;

    #[Unique]
    public string $code;
}
