<?php

declare(strict_types=1);

namespace Eyrie\Expression;

final readonly class Not implements Node
{
    public function __construct(public Node $operand) {}
}
