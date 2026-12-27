<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Profiler;

use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Profiler panel: the statements of the request, and how the query closures were found in the cache.
 *
 * @internal
 */
final class EyrieDataCollector extends AbstractDataCollector
{
    /** The id of the tag data_collector: the profiler finds the panel by it. */
    public function getName(): string
    {
        return 'eyrie';
    }

    public function __construct(private readonly QueryLog $log, private readonly Database $database, private readonly ?DocumentStore $documents = null)
    {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $cache = $this->database->compiler->stats;
        foreach ($this->documents->compiler->stats ?? [] as $origin => $closures) {
            $cache[$origin] += $closures;
        }
        $this->data = [
            'queries' => array_map(static fn (array $query) => ['sql' => $query['sql'], 'params' => array_map(self::export(...), $query['params']), 'milliseconds' => $query['milliseconds']], $this->log->queries()),
            'count' => $this->log->count(),
            'milliseconds' => array_sum(array_column($this->log->queries(), 'milliseconds')),
            'cache' => $cache,
        ];
    }

    /** @return list<array{sql: string, params: list<string>, milliseconds: float}> */
    public function getQueries(): array
    {
        /** @var list<array{sql: string, params: list<string>, milliseconds: float}> $queries set by collect() */
        $queries = $this->data['queries'] ?? [];

        return $queries;
    }

    public function getCount(): int
    {
        $count = $this->data['count'] ?? 0;

        return \is_int($count) ? $count : 0;
    }

    public function getMilliseconds(): float
    {
        $milliseconds = $this->data['milliseconds'] ?? 0.0;

        return \is_float($milliseconds) || \is_int($milliseconds) ? (float) $milliseconds : 0.0;
    }

    /** @return array{memory: int, file: int, compiled: int} closures found in memory, in the file cache, or translated */
    public function getCache(): array
    {
        /** @var array{memory: int, file: int, compiled: int} $cache set by collect() */
        $cache = $this->data['cache'] ?? ['memory' => 0, 'file' => 0, 'compiled' => 0];

        return $cache;
    }

    public static function getTemplate(): string
    {
        return '@Eyrie/collector.html.twig';
    }

    private static function export(mixed $value): string
    {
        return match (true) {
            null === $value => 'NULL',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => var_export($value, true),
            default => get_debug_type($value),
        };
    }
}
