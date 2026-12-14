<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Property of the lambda parameter: `$u->age`. */
final readonly class Member implements Node
{
    public function __construct(public string $property) {}
}
