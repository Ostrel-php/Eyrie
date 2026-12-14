<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Doctrine;

use Doctrine\ORM\Mapping as ORM;

/** The same table as App\Order, mapped for Doctrine. */
#[ORM\Entity]
#[ORM\Table(name: 'orders')]
class Order
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public int $id;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(name: 'user_id', nullable: false)]
    public User $user;

    #[ORM\Column]
    public int $amount;

    #[ORM\Column(name: 'placed_at', type: 'datetimetz_immutable')]
    public \DateTimeImmutable $placedAt;
}
