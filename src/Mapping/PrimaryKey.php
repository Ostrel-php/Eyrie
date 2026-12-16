<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * Marks the primary key, when it is not the `id` property. Several properties make a composite key, and a property typed
 * with an entity can be one of them: `#[PrimaryKey] public Order $order`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class PrimaryKey
{
}
