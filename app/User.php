<?php

declare(strict_types=1);

namespace App;

use Eyrie\Mapping\Entity;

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
    ) {}
}
