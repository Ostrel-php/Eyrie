<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * Measures one application on one runtime, and writes a JSON line for each scenario: called by bench.sh, read by report.php.
 *
 *   php run.php --app=eyrie|doctrine --runtime=fpm|worker [--round=1] [--seconds=3] [--concurrency=4] [--only=text]
 *
 * The requests come from a fixed seed: both applications read the same rows.
 */

$options = getopt('', ['app:', 'runtime:', 'round:', 'seconds:', 'concurrency:', 'only:']);
$app = (string) ($options['app'] ?? 'eyrie');
$runtime = (string) ($options['runtime'] ?? 'worker');
$round = (int) ($options['round'] ?? 1);
$concurrency = (int) ($options['concurrency'] ?? 4);
$server = 'fpm' === $runtime ? 'http://nginx:'.('eyrie' === $app ? 8091 : 8092) : "http://$app-worker:8080";

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', 'shop');
// the processor time of the containers of the application and of PostgreSQL, in microseconds
$cpu = static fn (): array => [
    (int) file_get_contents($server.'/cpu'),
    (int) $pdo->query("SELECT split_part(split_part(pg_read_file('/sys/fs/cgroup/cpu.stat'), E'\n', 1), ' ', 2)")->fetchColumn(),
];

foreach (require __DIR__.'/requests.php' as $name => $request) {
    if (false === stripos($name, (string) ($options['only'] ?? ''))) {
        continue;
    }
    load($server, $request, 1, $concurrency, 0); // warm-up: opcache, connections, caches
    $speed = speed();
    $before = $cpu();
    $result = load($server, $request, (float) ($options['seconds'] ?? 3), $concurrency, $round);
    $after = $cpu();
    echo json_encode([
        'scenario' => $name, 'app' => $app, 'runtime' => $runtime, 'round' => $round, 'concurrency' => $concurrency,
        'php' => ($after[0] - $before[0]) / $result['requests'] / 1000,
        'database' => ($after[1] - $before[1]) / $result['requests'] / 1000,
        'speed' => max($speed, speed()), // the machine may be slowed down before or after
    ] + $result, \JSON_THROW_ON_ERROR), "\n";
}
// the writes leave work to PostgreSQL: do it now, not during the next measure
$pdo->exec('VACUUM ANALYZE');
$pdo->exec('CHECKPOINT');

/** Milliseconds of a fixed computation: it changes when other programs use the machine. */
function speed(): float
{
    $times = [];
    for ($i = 0; $i < 5; ++$i) {
        $start = hrtime(true);
        for ($j = 0, $x = 0; $j < 5_000_000; ++$j) {
            $x = ($x * 31 + $j) % 1_000_003;
        }
        $times[] = (hrtime(true) - $start) / 1e6;
    }

    return median($times);
}

/**
 * @param Closure(Random\Randomizer): array{0: string, 1: string, 2?: string} $request
 *
 * @return array{requests: int, rate: float, median: float, p95: float, memory: float} requests per second, milliseconds
 *                                                                                     of the responses, peak memory in MB
 */
function load(string $server, Closure $request, float $seconds, int $concurrency, int $seed): array
{
    $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
    $times = $memory = [];
    $multi = curl_multi_init();
    $send = static function (CurlHandle $curl) use ($multi, $server, $request, $random): void {
        $r = $request($random);
        curl_setopt_array($curl, [
            \CURLOPT_URL => $server.str_replace(' ', '%20', $r[1]),
            \CURLOPT_CUSTOMREQUEST => $r[0],
            \CURLOPT_POSTFIELDS => $r[2] ?? null,
            \CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        curl_multi_add_handle($multi, $curl);
    };
    for ($i = 0; $i < $concurrency; ++$i) {
        $curl = curl_init();
        curl_setopt_array($curl, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$memory): int {
            if (str_starts_with(strtolower($line), 'x-memory-kb:')) {
                $memory[] = (int) substr($line, 12) / 1024;
            }

            return strlen($line);
        }]);
        $send($curl);
    }
    $start = $stop = hrtime(true);
    $end = $start + $seconds * 1e9;
    $running = $concurrency;
    while ($running > 0) {
        curl_multi_exec($multi, $active);
        while (false !== $done = curl_multi_info_read($multi)) {
            $curl = $done['handle'];
            $status = curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
            if (!in_array($status, [200, 201, 409], true)) { // 409: two requests changed the same product, rightly refused
                throw new RuntimeException(sprintf('%s answered %d: %s', curl_getinfo($curl, \CURLINFO_EFFECTIVE_URL), $status, substr(strip_tags((string) curl_multi_getcontent($curl)), 0, 300)));
            }
            $times[] = curl_getinfo($curl, \CURLINFO_TOTAL_TIME_T) / 1000;
            curl_multi_remove_handle($multi, $curl);
            $stop = hrtime(true);
            $stop < $end ? $send($curl) : --$running;
        }
        curl_multi_select($multi, 0.05);
    }
    sort($times);

    return [
        'requests' => count($times),
        'rate' => count($times) / (($stop - $start) / 1e9),
        'median' => median($times),
        'p95' => $times[(int) (count($times) * 0.95)],
        'memory' => median($memory),
    ];
}

/** @param non-empty-list<float|int> $values */
function median(array $values): float
{
    sort($values);

    return (float) $values[intdiv(count($values), 2)];
}
