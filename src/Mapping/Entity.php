<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Entity
{
    /**
     * @param string|null $table   the table, by default the name of the class in snake case: `OrderLine` gives `order_line`
     * @param string|null $comment a comment written on the table by the migrations, except on SQLite, which has none
     */
    public function __construct(public ?string $table = null, public ?string $comment = null)
    {
    }
}
