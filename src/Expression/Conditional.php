<?php

declare(strict_types=1);

namespace Eyrie\Expression;

final readonly class Conditional implements Node
{
    public function __construct(public Node $condition, public Node $then, public Node $else) {}
}
