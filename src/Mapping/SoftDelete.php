<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * A nullable `DateTimeImmutable` property telling when the row was deleted: the deleted rows are left out of the queries,
 * the collections and the subqueries of the entity. `Database::softDelete()` writes it, `Query::withDeleted()` reads them.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class SoftDelete
{
}
