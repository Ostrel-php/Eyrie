<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Projection `[...]`, only at the root of a select. */
final readonly class ArrayLiteral implements Node
{
    /** @param array<int|string, Node> $items */
    public function __construct(public array $items) {}
}
