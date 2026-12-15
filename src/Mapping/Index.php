<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * An index created by the migrations: on a property, or on an entity with the names of several properties.
 *
 * `#[Index('name', 'price', where: 'active')]` is partial, `#[Index(using: 'gin')]` has another method than `btree`, and
 * `#[Index(expression: 'lower(email)')]` is set on the entity.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Index
{
    use IndexOptions;
}
