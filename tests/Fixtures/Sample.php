<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

/** Texts and dates to compare the functions of PHP with their SQL. Its table is created by the test. */
#[Entity(table: 'samples')]
final class Sample
{
    public private(set) int $id;

    public function __construct(
        public string $text,
        public \DateTimeImmutable $start,
        public ?\DateTimeImmutable $end,
        #[Column(type: 'TIMESTAMP')]
        public \DateTimeImmutable $local,
    ) {
    }
}
