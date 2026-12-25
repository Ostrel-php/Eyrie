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
use Eyrie\Mapping\Unique;
use Illuminate\Contracts\Auth\Authenticatable;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A user, for Symfony and for Laravel. */
#[Entity(table: 'bridge_accounts')]
#[UniqueEntity(['email'])]
#[UniqueEntity(['nickname', 'level'], message: '{{ value }} is taken.', errorPath: 'nickname')]
final class Account implements UserInterface, PasswordAuthenticatedUserInterface, Authenticatable
{
    public private(set) int $id;
    public ?string $rememberToken = null;

    public function __construct(#[Unique] public string $email, public string $password = '', public ?string $nickname = null, public int $level = 1)
    {
    }

    public function getUserIdentifier(): string
    {
        return '' === $this->email ? 'nobody' : $this->email;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return $this->id;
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
        return (string) $this->rememberToken;
    }

    /** @param string $value */
    public function setRememberToken($value): void
    {
        $this->rememberToken = $value;
    }

    public function getRememberTokenName(): string
    {
        return 'rememberToken';
    }
}
