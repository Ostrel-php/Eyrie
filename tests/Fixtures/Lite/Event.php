<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Lite;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;

/** Dates stored in three ways, and default values. */
#[Entity(table: 'events')]
#[Index('startsAt', where: 'open')]
final class Event
{
    public private(set) int $id;

    #[Column(type: 'DATE')]
    #[Index]
    public \DateTimeImmutable $day;

    #[Column(type: 'TIMESTAMP')]
    public \DateTimeImmutable $opensAt;

    /** @param array<mixed> $tags */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public ?Place $place = null,
        #[Column(type: 'NUMERIC(10, 2)', default: '9.5')]
        public float $price = 0.0,
        public array $tags = [],
        #[Column(default: 'true')]
        public bool $open = true,
    ) {
        $this->day = $this->opensAt = $startsAt;
    }

    #[Column(default: 'now()')]
    public private(set) \DateTimeImmutable $createdAt;
}
