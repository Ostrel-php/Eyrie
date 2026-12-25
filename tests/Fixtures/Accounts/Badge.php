<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Accounts;

use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Unique;

/** A relation in a unique key, a soft delete, and the types whose values a request gives as texts. */
#[Entity(table: 'bridge_badges')]
#[Unique('owner', 'label')]
#[UniqueEntity(['owner', 'label'], errorPath: 'label')]
final class Badge
{
    public private(set) int $id;

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        public Account $owner,
        public string $label,
        public Rank $rank = Rank::Junior,
        public float $score = 0.0,
        public bool $active = false,
        #[Column(type: 'uuid')]
        public ?string $token = null,
        #[Column(type: 'NUMERIC(10,2)')]
        public string $price = '0.00',
    ) {
    }
}
