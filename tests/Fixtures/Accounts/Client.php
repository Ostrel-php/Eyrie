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
use Eyrie\Mapping\Version;
use Illuminate\Contracts\Auth\Authenticatable;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A user whose tenant is a relation, with a version, a readonly password, and another identifier than its primary key. */
#[Entity(table: 'bridge_clients')]
#[UniqueEntity(['email'], allTenants: true)]
final class Client implements UserInterface, PasswordAuthenticatedUserInterface, Authenticatable
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    #[Tenant]
    public Shop $shop;

    public function __construct(public int $number, public string $email, public readonly string $password = '')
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

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getAuthIdentifierName(): string
    {
        return 'number';
    }

    public function getAuthIdentifier(): int
    {
        return $this->number;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return $this->password;
    }

    public function getRememberToken(): string
    {
        return '';
    }

    /** @param string $value */
    public function setRememberToken($value): void
    {
    }

    public function getRememberTokenName(): string
    {
        return '';
    }
}
