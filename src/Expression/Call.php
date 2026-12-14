<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * Canonical function (startsWith, in, lower...): each translator renders it in its own dialect.
 *
 * @internal
 */
final readonly class Call implements Node
{
    /** @param list<Node> $args */
    public function __construct(public string $function, public array $args)
    {
    }
}
