<?php

declare(strict_types=1);

namespace Eyrie\Mapping;

/** Optional: every non-static property is mapped by convention (snake_case name). */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    public function __construct(public ?string $name = null) {}
}
