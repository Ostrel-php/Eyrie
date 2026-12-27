<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures\Web;

use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Document\Mapping\Document;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\Version;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Team;
use Illuminate\Contracts\Auth\Authenticatable;
use MongoDB\BSON\ObjectId;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A user stored in MongoDB, for Symfony and for Laravel. */
#[Document(collection: 'editors')]
#[UniqueEntity(['email'])]
#[Unique('team', 'email')]
final class Editor implements UserInterface, PasswordAuthenticatedUserInterface, Authenticatable
{
    public private(set) ObjectId $id;
    #[Tenant]
    public Team $team;
    #[Version]
    public int $version;
    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    public ?string $rememberToken = null;

    public function __construct(public string $email, public string $password = '', public int $level = 1, public ?Address $address = null)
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

    public function getAuthIdentifier(): string
    {
        return (string) $this->id;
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
