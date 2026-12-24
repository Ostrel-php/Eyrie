<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/** Receives every statement Eyrie runs: for profilers and logs. */
interface QueryLogger
{
    /**
     * Called after each statement that succeeded, with its SQL and its parameters.
     *
     * @param string      $sql          the statement as sent to the database
     * @param list<mixed> $params       the values of its parameters, after conversion
     * @param float       $milliseconds the time that the statement took
     */
    public function log(string $sql, array $params, float $milliseconds): void;
}
