<?php

declare(strict_types=1);

namespace App;

final readonly class UserSummary
{
    public function __construct(
        public int $id,
        public string $label,
        public \DateTimeImmutable $since,
        public string $source = 'db',
    ) {}
}
