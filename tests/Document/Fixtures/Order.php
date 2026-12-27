<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;

#[Document(collection: 'orders')]
final class Order
{
    public int $id;
    public string $number;
    public ?string $note = null;
    public int $total;
    public ?int $discount = null;
    public bool $paid = false;
    public Status $status = Status::Open;
    #[StoredAs('created')]
    public \DateTimeImmutable $createdAt;
    public ?\DateTimeImmutable $paidAt = null;
    public Address $shipping;
    public ?Address $billing = null;
    /** @var list<Line> */
    #[ListOf(Line::class)]
    public array $lines = [];
    /** @var list<string> */
    #[ListOf('string')]
    public array $tags = [];
    /** @var array<mixed> */
    public array $data = [];
    public ?Customer $customer = null;
}
