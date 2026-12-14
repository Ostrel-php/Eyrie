<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Doctrine;

use App\UserStatus;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** The same table as App\User, mapped for Doctrine. */
#[ORM\Entity]
#[ORM\Table(name: 'users')]
class User
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public int $id;

    #[ORM\Column]
    public string $email;

    #[ORM\Column(name: 'first_name')]
    public string $firstName;

    #[ORM\Column(name: 'last_name')]
    public string $lastName;

    #[ORM\Column]
    public int $age;

    #[ORM\Column(enumType: UserStatus::class)]
    public UserStatus $status;

    #[ORM\Column(nullable: true)]
    public ?string $nickname;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'country_id', nullable: true)]
    public ?Country $country;

    /** @var Collection<int, Order> */
    #[ORM\OneToMany(targetEntity: Order::class, mappedBy: 'user')]
    public Collection $orders;
}
