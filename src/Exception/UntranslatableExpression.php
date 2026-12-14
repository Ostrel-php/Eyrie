<?php

declare(strict_types=1);

namespace Eyrie\Exception;

/** Thrown at compile time: never a silent evaluation in PHP (lesson learned from EF Core 3). */
final class UntranslatableExpression extends \LogicException
{
    public static function at(string $reason, string $code, string $file, int $line): self
    {
        return new self(sprintf('%s: `%s` (%s:%d)', $reason, $code, $file, $line));
    }
}
