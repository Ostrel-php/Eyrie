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
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Version;

#[Entity(table: 'products')]
#[Index('price', 'id')]
final class Product
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    /** @var list<Category> */
    #[LinkedBy(Category::class, table: 'product_categories')]
    public array $categories;

    /** @var list<Review> */
    #[ReferencedBy(Review::class, 'product')]
    public array $reviews;

    public function __construct(
        public string $name,
        public string $description,
        /** In cents. */
        public int $price,
        public int $stock,
        public bool $active,
        #[Column(type: 'TIMESTAMPTZ(0)')]
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
