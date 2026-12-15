<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Expression\Node;

/** @internal */
final readonly class ParsedLambda
{
    /**
     * @param list<string> $slots      PHP code of each Captured value, captured variables rewritten as $__v['name']
     * @param bool         $needsBind  the slots use $this / self / static and must be bound to the closure scope
     * @param bool         $hasQueries some slots are queries, which must belong to the database that reads them
     */
    public function __construct(
        public Node $body,
        public array $slots,
        public bool $needsBind,
        public bool $hasQueries = false,
    ) {
    }
}
