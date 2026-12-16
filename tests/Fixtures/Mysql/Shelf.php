<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Mysql;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;

#[Entity(table: 'my_shelves')]
final class Shelf
{
    public private(set) int $id;

    /** @var list<Book> */
    #[ReferencedBy(Book::class, 'shelf')]
    public array $books;

    public function __construct(
        public string $name,
        public ?self $above = null,
        /** Compared without case and accents. */
        #[Unique]
        #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_0900_ai_ci')]
        public ?string $place = null,
    ) {
    }
}
