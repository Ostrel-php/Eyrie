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
    /** @param list<mixed> $params */
    public function log(string $sql, array $params, float $milliseconds): void;
}
