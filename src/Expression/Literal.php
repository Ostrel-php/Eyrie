<?php

declare(strict_types=1);

namespace Eyrie\Expression;

/** Constant that is safe to inline: null, bool, int, float. */
final readonly class Literal implements Node
{
    public function __construct(public null|bool|int|float $value) {}
}
