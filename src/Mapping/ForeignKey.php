<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * Optional: a property typed with an entity holds a foreign key by convention, in the column named after
 * the property in snake case followed by `_id`. When the primary key of the entity has several columns, each one is named
 * after the property and the column of the key.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ForeignKey
{
    /**
     * @param string|array<string, string>|null $column  the name of the column, or of each one by property of the primary key: `['order' => 'order_id', 'product' => 'product_id']`
     * @param string|null                       $comment a comment written on the column by the migrations, except on SQLite, which has none
     */
    public function __construct(public string|array|null $column = null, public ?string $comment = null)
    {
    }
}
