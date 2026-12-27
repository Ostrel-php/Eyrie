<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/**
 * Conditions added to the queries of Database::filtered() or DocumentStore::filtered(), such as the tenant of the request or the rows not deleted.
 */
interface Filter
{
    /**
     * The condition that the rows of an entity, or the documents of a class, must match, such as `fn(Invoice $i) => $i->region === $this->region`, or
     * null when this filter does not apply to the entity. The closure is translated as the one of where(): it may use the
     * properties of the filter, sent as parameters.
     *
     * @param class-string $class the entity or the document queried
     */
    public function condition(string $class): ?\Closure;
}
