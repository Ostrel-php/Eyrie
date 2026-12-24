<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * The property holding the tenant of a row, a column or a many-to-one relation: the queries and the writes of the entity
 * only see the rows of `Database::forTenant()`, and throw without a tenant, unless `Database::allTenants()` is used.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Tenant
{
}
