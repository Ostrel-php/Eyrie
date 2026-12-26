<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * A statement that creates, changes or runs a query builder.
 *
 * @internal
 */
final readonly class Step
{
    /**
     * @param array<Stmt>        $block  the statements around it
     * @param Builder|null       $before null when it creates the builder
     * @param string|false|null  $method what runs the query, null when the builder is given, false when it does not run
     * @param int                $loops  how many loops are around it
     * @param Stmt\Foreach_|null $loop   the loop that joins its conditions with OR
     */
    public function __construct(
        public Stmt $stmt,
        public array $block,
        public Expr $expr,
        public ?Builder $before,
        public Builder $after,
        public string|false|null $method = false,
        public int $loops = 0,
        public ?Stmt\Foreach_ $loop = null,
    ) {
    }
}
