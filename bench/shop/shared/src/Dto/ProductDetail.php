<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\Dto;

final readonly class ProductDetail
{
    /**
     * @param list<string>     $categories
     * @param list<ReviewItem> $reviews
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public int $price,
        public int $stock,
        public array $categories,
        public ?float $rating,
        public array $reviews,
    ) {
    }
}
