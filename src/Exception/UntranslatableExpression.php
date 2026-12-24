<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** Thrown at compile time: never a silent evaluation in PHP (lesson learned from EF Core 3). */
final class UntranslatableExpression extends \LogicException implements EyrieException
{
    public static function at(string $reason, string $code, string $file, int $line): self
    {
        return new self(\sprintf('%s: `%s` (%s:%d)', $reason, $code, $file, $line));
    }
}
