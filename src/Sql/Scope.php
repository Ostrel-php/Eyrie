<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Mapping\Metadata;

/**
 * The table read by the parameter of a closure, with the joins that its navigations need.
 *
 * @internal
 */
final class Scope
{
    /** @var array<string, string> SQL by alias */
    public array $joins = [];
    /** Nothing but the primary key was read from the element of a many-to-many collection: the link table is enough. */
    public bool $linked;

    /** @param string|null $key the column of the link table holding the primary key of the element, in a many-to-many collection */
    public function __construct(public readonly Metadata $meta, public readonly string $alias, public readonly ?string $key = null)
    {
        $this->linked = null !== $key;
    }
}
