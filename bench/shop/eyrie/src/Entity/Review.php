<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;

#[Entity(table: 'reviews')]
#[Index('product', 'createdAt')]
final class Review
{
    public private(set) int $id;

    public function __construct(
        public Product $product,
        public Customer $customer,
        public int $rating,
        public ?string $comment,
        #[Column(type: 'TIMESTAMPTZ(0)')]
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
