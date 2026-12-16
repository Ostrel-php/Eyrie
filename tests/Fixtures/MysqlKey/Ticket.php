<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\MysqlKey;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

/** Its key is computed by the database, which does not number it. */
#[Entity(table: 'my_tickets')]
final class Ticket
{
    #[PrimaryKey, Column(type: 'uuid', default: 'gen_random_uuid()')]
    public private(set) string $code;

    public function __construct(public string $title)
    {
    }
}
