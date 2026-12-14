<?php

declare(strict_types=1);

namespace Eyrie\Mapping;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Entity
{
    public function __construct(public ?string $table = null) {}
}
