<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ManyToMany;
use Eyrie\Mapping\OneToMany;
use Eyrie\Mapping\OneToOne;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public string $firstName,
        public string $lastName,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    public ?Country $country;

    /** @var list<Order> */
    #[OneToMany(Order::class, mappedBy: 'user')]
    public array $orders;

    #[OneToOne(mappedBy: 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[ManyToMany(Tag::class, table: 'user_tags')]
    public array $tags;
}
