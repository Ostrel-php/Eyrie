<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'reviews')]
class Review
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) int $id;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'reviews'), ORM\JoinColumn(nullable: false)]
        public Product $product,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        public Customer $customer,
        #[ORM\Column]
        public int $rating,
        #[ORM\Column]
        public ?string $comment,
        #[ORM\Column(type: 'datetimetz_immutable')]
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
