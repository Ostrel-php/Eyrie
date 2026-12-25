<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Filters;

use Eyrie\Filter;

/** The rows of one entity that match a condition. */
final readonly class Only implements Filter
{
    /** @param class-string $class */
    public function __construct(private string $class, private \Closure $condition)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return $class === $this->class ? $this->condition : null;
    }
}
