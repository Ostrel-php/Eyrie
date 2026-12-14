<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Value computed in PHP at run time (captured variable, constant, local call...). */
final readonly class Captured implements Node
{
    public function __construct(public int $slot) {}
}
