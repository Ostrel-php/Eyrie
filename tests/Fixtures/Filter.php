<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

/** An object with a where() method that is not a query. */
final class Filter
{
    /**
     * @param \Closure(\stdClass): bool $predicate
     *
     * @return list<\Closure>
     */
    public function where(\Closure $predicate): array
    {
        return [$predicate];
    }
}
