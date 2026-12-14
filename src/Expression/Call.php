<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Canonical function (startsWith, in, lower...): each translator renders it in its own dialect. */
final readonly class Call implements Node
{
    /** @param list<Node> $args */
    public function __construct(public string $function, public array $args) {}
}
