<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/**
 * A closure that Eyrie cannot translate to SQL, or to MongoDB for the documents, thrown when the query is first translated:
 * when it runs, by toSql() or toCommand(), or by warm(). The message gives the expression, its file and its line. Eyrie
 * never evaluates a part of a query in PHP instead (lesson learned from EF Core 3). The PHPStan rule reports these closures
 * before they run.
 */
final class UntranslatableExpression extends \LogicException implements EyrieException
{
    /**
     * @internal created by the translator
     */
    public static function at(string $reason, string $code, string $file, int $line): self
    {
        return new self(\sprintf('%s: `%s` (%s:%d)', $reason, $code, $file, $line));
    }
}
