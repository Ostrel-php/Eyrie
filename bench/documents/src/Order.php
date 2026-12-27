<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Documents;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Mapping\Index;

#[Document(collection: 'orders')]
#[Index('lines.sku')]
final class Order
{
    /** @param list<Line> $lines */
    public function __construct(
        public int $id,
        public Customer $customer,
        public Address $shipping,
        #[ListOf(Line::class)]
        public array $lines,
        public int $total,
        public ?string $note,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
