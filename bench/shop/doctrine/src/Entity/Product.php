<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'products')]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) int $id;

    #[ORM\Version, ORM\Column(type: 'integer')]
    public private(set) int $version;

    /** @var Collection<int, Category> */
    #[ORM\ManyToMany(targetEntity: Category::class, inversedBy: 'products')]
    #[ORM\JoinTable(name: 'product_categories')]
    public Collection $categories;

    /** @var Collection<int, Review> */
    #[ORM\OneToMany(targetEntity: Review::class, mappedBy: 'product')]
    public Collection $reviews;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public string $description,
        /** In cents. */
        #[ORM\Column]
        public int $price,
        #[ORM\Column]
        public int $stock,
        #[ORM\Column]
        public bool $active,
        #[ORM\Column(type: 'datetimetz_immutable')]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->categories = new ArrayCollection();
        $this->reviews = new ArrayCollection();
    }
}
