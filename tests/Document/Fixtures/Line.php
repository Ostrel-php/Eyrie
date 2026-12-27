<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\ListOf;
use Eyrie\Mapping\ValueObject;

#[ValueObject]
final readonly class Line
{
    /** @param list<int> $marks */
    public function __construct(
        public string $sku,
        public int $quantity,
        public int $minimum = 1,
        public float $price = 1.5,
        public ?string $comment = null,
        #[ListOf('int')]
        public array $marks = [],
    ) {
    }
}
