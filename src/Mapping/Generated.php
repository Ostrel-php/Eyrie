<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * A value computed by the database, by a trigger or from the other columns of the row: it is never written, and read back
 * after each insert and update. With an SQL expression, such as `#[Generated('unit_price * quantity')]`, the migrations
 * create the column that computes it.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Generated
{
    /**
     * @param string|null $expression the SQL that computes the value from the other columns, null when a trigger or a default
     *                                of the database sets it
     */
    public function __construct(public ?string $expression = null)
    {
    }
}
