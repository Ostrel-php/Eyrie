<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

/**
 * Where a lambda is in the source code: enough to find it, translate it and compute its cache key,
 * from a running closure or, to warm the cache, from the source alone.
 *
 * @internal
 */
final readonly class LambdaSource
{
    /**
     * @param list<string> $params  names of the parameters
     * @param list<string> $used    names of the captured variables, sorted
     * @param bool         $partial a partial function application (PHP 8.6), which has no body
     */
    public function __construct(
        public string $file,
        public int $startLine,
        public int $endLine,
        public array $params,
        public array $used,
        public bool $partial = false,
    ) {
    }

    public static function of(\ReflectionFunction $r): self
    {
        $used = array_keys($r->getClosureUsedVariables());
        sort($used);

        return new self(
            (string) $r->getFileName(),
            (int) $r->getStartLine(),
            (int) $r->getEndLine(),
            array_map(static fn (\ReflectionParameter $p) => $p->name, $r->getParameters()),
            $used,
            str_starts_with($r->getName(), '{closure:pfa:'),
        );
    }

    /** @param class-string $class */
    public function key(string $purpose, string $class, int $format): string
    {
        return $format.':'.$this->file.':'.$this->startLine.':'.$this->endLine.':'.$purpose.':'.$class.':'.implode(',', $this->params).':'.implode(',', $this->used);
    }
}
