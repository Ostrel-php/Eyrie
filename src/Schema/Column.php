<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/** @internal */
final readonly class Column
{
    /**
     * @param string       $type       normalized by ColumnType, such as `bigint`
     * @param list<string> $compatible base types already in a database that hold the same PHP values
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable = false,
        public ?string $default = null,
        public bool $identity = false,
        public array $compatible = [],
    ) {
    }
}
