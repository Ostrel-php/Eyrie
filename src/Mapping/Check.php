<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * A condition that the database checks on each row that it writes, such as `#[Check('price >= 0')]`, on a property or on the
 * class. The generated migrations create it, and drop it when it is no longer declared. Its name starts with the table and the
 * expression, which the error of the database gives.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Check
{
    /** @param string $expression the SQL condition on the columns of the row. A row where it is null is accepted, as in SQL */
    public function __construct(public string $expression)
    {
    }
}
