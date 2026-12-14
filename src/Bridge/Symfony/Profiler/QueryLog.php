<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Profiler;

use Eyrie\QueryLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The statements of the current request, for the profiler. Reset between requests in worker mode.
 *
 * @internal
 */
final class QueryLog implements QueryLogger, ResetInterface
{
    /** Kept statements: a long command should not keep every statement in memory. */
    private const int LIMIT = 1_000;

    /** @var list<array{sql: string, params: list<mixed>, milliseconds: float}> */
    private array $queries = [];
    private int $count = 0;

    public function log(string $sql, array $params, float $milliseconds): void
    {
        ++$this->count;
        if (\count($this->queries) < self::LIMIT) {
            $this->queries[] = ['sql' => $sql, 'params' => $params, 'milliseconds' => $milliseconds];
        }
    }

    /** @return list<array{sql: string, params: list<mixed>, milliseconds: float}> */
    public function queries(): array
    {
        return $this->queries;
    }

    public function count(): int
    {
        return $this->count;
    }

    public function reset(): void
    {
        $this->queries = [];
        $this->count = 0;
    }
}
