<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use App\User;
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

// Boot: once per request on FPM / FrankenPHP classic mode, once per worker otherwise.
$db = new Database(
    static fn () => new PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')), // a closure: a worker reconnects
    sys_get_temp_dir().'/eyrie-cache', // per container: each runtime runs as a different user
);

$requests = 0;

return static function () use ($db, &$requests): void {
    ++$requests;

    $min = $_GET['min'] ?? null;
    $min = is_numeric($min) ? (int) $min : 18;
    $users = $db->from(User::class)
        ->where(static fn (User $u) => $u->age >= $min)
        ->orderBy(static fn (User $u) => $u->id)
        ->select(static fn (User $u) => ['id' => $u->id, 'email' => $u->email])
        ->toList();

    header('Content-Type: application/json');
    echo json_encode([
        'sapi' => \PHP_SAPI,
        'worker' => defined('EYRIE_WORKER'),
        'pid' => getmypid(),
        'requests' => $requests,
        'cache' => $db->compiler->stats,
        'memory' => memory_get_usage(),
        'users' => $users,
    ]), "\n";
};
