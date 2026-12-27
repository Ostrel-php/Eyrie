<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

/**
 * The references that include() loads from a document, as a tree by property.
 *
 * @internal
 */
final class Inclusion
{
    /** @var list<array<mixed>> the conditions on the documents of a collection */
    public array $conditions = [];
    /** @var array<string, self> */
    public array $next = [];
}
