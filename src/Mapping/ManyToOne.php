<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * Optional: a property typed with an entity is a many-to-one relation by convention, stored in the
 * column named after the property in snake case followed by `_id`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ManyToOne
{
    public function __construct(public ?string $column = null)
    {
    }
}
