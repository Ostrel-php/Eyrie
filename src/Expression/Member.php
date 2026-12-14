<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * A property reached from a lambda parameter: `$u->age`, or through relations: `$o->user->country->code`.
 *
 * @internal
 */
final readonly class Member implements Node
{
    /**
     * @param int          $scope the lambda parameter: 0 for the query closure, 1 for a closure nested in it...
     * @param list<string> $path  the properties, from the parameter
     */
    public function __construct(public int $scope, public array $path)
    {
    }
}
