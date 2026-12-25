<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * A collection of entities linked by a table holding both primary keys. By default, its columns are the class names
 * in snake case followed by `_id`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class LinkedBy
{
    /**
     * @param class-string                  $entity       the other entity
     * @param string                        $table        the link table
     * @param string|null                   $column       its column holding the primary key of this entity
     * @param string|null                   $targetColumn its column holding the primary key of the other entity
     * @param array<string, \SortDirection> $orderBy      the order of the collection: properties of the other entity, with their
     *                                                    direction. The primary key follows
     * @param string|null                   $indexBy      the property of the other entity whose values are the keys of the
     *                                                    collection: an int, a string or a backed enum, which cannot be null
     */
    public function __construct(
        public string $entity,
        public string $table,
        public ?string $column = null,
        public ?string $targetColumn = null,
        public array $orderBy = [],
        public ?string $indexBy = null,
    ) {
    }
}
