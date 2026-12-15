<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * The tables of the results written by run.php. Each value is the one of the best round: the other programs of the
 * machine can only add time to a measure, so that the least disturbed round is the closest to the cost of the request.
 */

$results = $speeds = [];
foreach (glob(__DIR__.'/var/results/*.jsonl') ?: [] as $file) {
    foreach (file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $r = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
        $results[$r['runtime']][$r['scenario']][$r['app']][] = $r;
        $speeds[] = $r['speed'];
        $rounds = max($rounds ?? 1, $r['round']);
        $concurrency = $r['concurrency'];
    }
}
$best = static fn (array $runs, string $key): float => 'rate' === $key ? max(array_column($runs, $key)) : min(array_column($runs, $key));
foreach (['fpm' => 'php-fpm and nginx', 'worker' => 'FrankenPHP, worker mode'] as $runtime => $label) {
    if (!isset($results[$runtime])) {
        continue;
    }
    printf("\n### %s\n\n%d requests at a time, best of %d rounds. Each cell: Eyrie / Doctrine.\n\n", $label, $concurrency, $rounds);
    echo "| Request | Processor time of PHP | Ratio | Processor time of PostgreSQL | Requests per second | Median response | Memory |\n|---|---:|---:|---:|---:|---:|---:|\n";
    foreach ($results[$runtime] as $scenario => ['eyrie' => $e, 'doctrine' => $d]) {
        $cell = static fn (string $key, int $decimals, string $unit): string => number_format($best($e, $key), $decimals).' / '.number_format($best($d, $key), $decimals).$unit;
        printf("| %s | %s | %.1fx | %s | %s | %s | %s |\n", $scenario, $cell('php', 2, ' ms'), $best($d, 'php') / $best($e, 'php'), $cell('database', 2, ' ms'), $cell('rate', 0, ''), $cell('median', 1, ' ms'), $cell('memory', 1, ' MB'));
    }
}
sort($speeds);
$slowdown = $speeds[(int) (count($speeds) * 0.9)] / $speeds[(int) (count($speeds) * 0.1)];
printf("\nMachine: the same computation took %.1f to %.1f ms during the measures.\n", $speeds[0], $speeds[count($speeds) - 1]);
if ($slowdown > 1.2) {
    printf("WARNING: other programs slowed the machine down (%.1fx between the fast and the slow measures): run it again on an idle machine.\n", $slowdown);
}
