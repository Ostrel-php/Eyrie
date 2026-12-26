<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Accounts;

use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A readonly password, a value object, and dates. */
#[Entity(table: 'bridge_guests')]
#[UniqueEntity(['code'])]
#[UniqueEntity(['contact.phone'], errorPath: 'contact')]
final class Guest implements UserInterface, PasswordAuthenticatedUserInterface
{
    public private(set) int $id;

    public function __construct(
        public string $code,
        public Contact $contact,
        public readonly string $password = 'hash',
        public ?\DateTimeImmutable $arrival = null,
        #[Column(type: 'date')]
        public ?string $birthday = null,
        #[Column(type: 'bigint')]
        public string $card = '0',
    ) {
    }

    public function getUserIdentifier(): string
    {
        return '' === $this->code ? 'nobody' : $this->code;
    }

    public function getRoles(): array
    {
        return [];
    }

    public function getPassword(): string
    {
        return $this->password;
    }
}
