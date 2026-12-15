<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

/**
 * Several closures of one chain of calls look the same from the outside: their order in the query tells them apart.
 *
 * @internal
 */
final class AmbiguousLambda extends \Exception
{
    /** @param int<2, max> $count */
    public function __construct(public readonly int $count)
    {
        parent::__construct();
    }
}
