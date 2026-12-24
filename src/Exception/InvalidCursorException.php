<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** The cursor given to `Query::page()` is malformed, or was built for a query with another order. */
final class InvalidCursorException extends \InvalidArgumentException implements EyrieException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The cursor is invalid, or was built for another sort.', previous: $previous);
    }
}
