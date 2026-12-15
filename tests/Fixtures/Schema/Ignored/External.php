<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\Ignored;

use Eyrie\Mapping\Entity;

/** An entity whose table is managed by another tool: it is in the ignored tables of the integration tests. */
#[Entity(table: 'ignored_externals')]
final class External
{
    public int $id;
}
