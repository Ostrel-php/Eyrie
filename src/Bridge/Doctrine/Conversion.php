<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use PhpParser\Node\Expr;

/**
 * The code of Eyrie, with what the developer has to check.
 *
 * @internal
 */
final readonly class Conversion
{
    /** @param list<string> $notes */
    public function __construct(public Expr $code, public array $notes = [])
    {
    }
}
