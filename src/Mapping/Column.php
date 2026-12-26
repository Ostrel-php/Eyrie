<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * Optional: every non-static property is mapped by convention (snake_case name). The type and the default are only
 * used by the migrations, when the PHP type does not say enough: `#[Column(type: 'NUMERIC(10, 2)', default: '0')]`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    /**
     * @param string|null $name    the name of the column, by default the name of the property in snake case
     * @param string|null $type    the type of the column in the database, such as `VARCHAR(100)` or `NUMERIC(10, 2)`
     * @param string|null $default an SQL expression, such as `now()` or `'0'`, used by the migrations
     * @param string|null $comment a comment written on the column by the migrations, except on SQLite, which has none
     */
    public function __construct(public ?string $name = null, public ?string $type = null, public ?string $default = null, public ?string $comment = null)
    {
    }
}
