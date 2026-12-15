<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * Both applications must give the same answers: php compare.php [requests by scenario]
 * The requests that write are sent to both too, and only their status is compared.
 */

$servers = ['http://nginx:8091', 'http://nginx:8092', 'http://eyrie-worker:8080', 'http://doctrine-worker:8080'];
$count = (int) ($argv[1] ?? 50);
$curl = curl_init();
$send = static function (string $server, array $request) use ($curl): array {
    curl_setopt_array($curl, [
        \CURLOPT_URL => $server.str_replace(' ', '%20', $request[1]), \CURLOPT_CUSTOMREQUEST => $request[0], \CURLOPT_RETURNTRANSFER => true,
        \CURLOPT_POSTFIELDS => $request[2] ?? '', \CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $body = (string) curl_exec($curl);

    return [curl_getinfo($curl, \CURLINFO_RESPONSE_CODE), $body];
};
$failed = 0;
foreach (require __DIR__.'/requests.php' as $name => $request) {
    $random = new Random\Randomizer(new Random\Engine\Mt19937(1));
    $different = 0;
    for ($i = 0; $i < $count; ++$i) {
        $r = $request($random);
        $answers = array_map(static fn (string $server) => $send($server, $r), $servers);
        $expected = 'GET' === $r[0] ? $answers : array_column($answers, 0);
        if (1 !== count(array_unique($expected, \SORT_REGULAR)) || 400 <= $answers[0][0]) {
            if (1 === ++$different) {
                echo "  $r[0] $r[1]\n";
                foreach ($answers as $j => [$status, $body]) {
                    printf("    %-30s %d %s\n", $servers[$j], $status, mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', strip_tags($body))), 0, 400, '...'));
                }
            }
        }
    }
    printf("%-48s %s\n", $name, 0 === $different ? 'the same' : "$different of $count differ");
    $failed += $different;
}
exit(0 === $failed ? 0 : 1);
