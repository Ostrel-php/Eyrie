<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * Projection `new Dto(...)`, only at the root of a select.
 *
 * @internal
 */
final readonly class NewObject implements Node
{
    /**
     * @param class-string            $class
     * @param array<int|string, Node> $args  string keys = named arguments
     */
    public function __construct(public string $class, public array $args)
    {
    }
}
