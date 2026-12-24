<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/**
 * Conditions added to the queries of a Database::filtered(), such as the tenant of the request or the rows not deleted.
 */
interface Filter
{
    /**
     * The condition that the rows of an entity must match, `fn(Invoice $i) => ...`, null when this filter does not apply to it.
     *
     * @param class-string $class
     */
    public function condition(string $class): ?\Closure;
}
