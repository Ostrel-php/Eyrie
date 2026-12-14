<?php

declare(strict_types=1);

namespace Eyrie\Expression;

final readonly class Binary implements Node
{
    public function __construct(public Op $op, public Node $left, public Node $right) {}
}
