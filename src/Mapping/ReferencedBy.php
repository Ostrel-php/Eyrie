<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * The entities whose property `$property` refers to this one, through the foreign key of their table. The type of the
 * property tells how many there are: an array for a collection, a nullable entity for one at most.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ReferencedBy
{
    /**
     * @param class-string                  $entity   the entity that holds the foreign key
     * @param string                        $property its property that refers to this entity
     * @param array<string, \SortDirection> $orderBy  the order of a collection: properties of the entity, with their direction,
     *                                                such as `['position' => \SortDirection::Ascending]`. The primary key follows
     * @param string|null                   $indexBy  the property of the entity whose values are the keys of a collection: an int,
     *                                                a string or a backed enum, which cannot be null
     */
    public function __construct(public string $entity, public string $property, public array $orderBy = [], public ?string $indexBy = null)
    {
    }
}
