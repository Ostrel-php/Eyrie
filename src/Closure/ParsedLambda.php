<?php

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Expression\Node;

final readonly class ParsedLambda
{
    /**
     * @param list<string> $slots PHP code of each Captured value, captured variables rewritten as $__v['name']
     * @param bool $needsBind the slots use $this / self / static and must be bound to the closure scope
     */
    public function __construct(
        public Node $body,
        public array $slots,
        public bool $needsBind,
    ) {}
}
