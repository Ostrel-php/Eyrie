<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Projection `new Dto(...)`, only at the root of a select. */
final readonly class NewObject implements Node
{
    /**
     * @param class-string $class
     * @param array<int|string, Node> $args string keys = named arguments
     */
    public function __construct(public string $class, public array $args) {}
}
