<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/** A collection of the entities whose many-to-one property `$mappedBy` points to this entity. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class OneToMany
{
    /** @param class-string $target */
    public function __construct(public string $target, public string $mappedBy)
    {
    }
}
