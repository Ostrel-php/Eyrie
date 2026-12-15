<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * An `int` property counting the writes of an entity: updating or deleting an entity that was changed since it was
 * loaded throws a StaleEntityException, instead of overwriting the change.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Version
{
}
