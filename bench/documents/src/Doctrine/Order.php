<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Documents\Doctrine;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

/** The same documents as Bench\Documents\Order, mapped for Doctrine. */
#[ODM\Document(collection: 'orders')]
class Order
{
    #[ODM\Id(strategy: 'NONE', type: 'int')]
    public int $id;

    #[ODM\ReferenceOne(targetDocument: Customer::class, storeAs: 'id')]
    public Customer $customer;

    #[ODM\EmbedOne(targetDocument: Address::class)]
    public Address $shipping;

    /** @var Collection<int, Line> */
    #[ODM\EmbedMany(targetDocument: Line::class)]
    public Collection $lines;

    #[ODM\Field]
    public int $total;

    #[ODM\Field]
    public ?string $note = null;

    #[ODM\Field(type: 'date_immutable')]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->lines = new ArrayCollection();
    }
}
