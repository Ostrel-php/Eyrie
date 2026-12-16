<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * A property without a column, such as a password before it is hashed: it is neither read nor written. An entity read from
 * the database has its default value.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class NotMapped
{
}
