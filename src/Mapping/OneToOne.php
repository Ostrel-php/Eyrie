<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * The side of a one-to-one relation without a column: the entity whose property `$mappedBy` points to this one, or null.
 * The other side holds the foreign key: it is mapped as a many-to-one relation, by convention.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class OneToOne
{
    public function __construct(public string $mappedBy)
    {
    }
}
