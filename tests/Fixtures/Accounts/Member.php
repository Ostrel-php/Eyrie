<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Accounts;

use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Tenant;
use Symfony\Component\Security\Core\User\UserInterface;

/** A user of one shop: the same email can be in another one. */
#[Entity(table: 'bridge_members')]
#[UniqueEntity(['email'])]
final class Member implements UserInterface
{
    public private(set) int $id;

    #[Tenant]
    public int $shopId;

    public function __construct(public string $email)
    {
    }

    public function getUserIdentifier(): string
    {
        return '' === $this->email ? 'nobody' : $this->email;
    }

    public function getRoles(): array
    {
        return [];
    }
}
