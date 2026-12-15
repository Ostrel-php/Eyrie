<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/** A unique constraint created by the migrations: on a property, or on an entity with the names of several properties. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Unique
{
    /** @var list<string> */
    public array $properties;

    public function __construct(string ...$properties)
    {
        $this->properties = array_values($properties);
    }
}
