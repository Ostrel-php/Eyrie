<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Exception\InvalidArgumentException;

/**
 * A PHP function or static method that stands for a function of the database in queries: its signature gives the types.
 * A query never calls it: its body can do the same computation in PHP, or throw.
 *
 * `#[SqlFunction('similarity')]`, or any SQL with the arguments by position: `#[SqlFunction(expression: '{0} ILIKE {1}')]`.
 */
#[\Attribute(\Attribute::TARGET_FUNCTION | \Attribute::TARGET_METHOD)]
final readonly class SqlFunction
{
    public function __construct(public ?string $name = null, public ?string $expression = null)
    {
        if ((null === $name) === (null === $expression)) {
            throw new InvalidArgumentException('#[SqlFunction] needs the name of a function, or an expression');
        }
    }
}
