<?php

declare(strict_types=1);

use App\User;
use Eyrie\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

// Boot: once per request on FPM / FrankenPHP classic mode, once per worker otherwise.
$db = new Database(
    new PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')),
    sys_get_temp_dir() . '/eyrie-cache', // per container: each runtime runs as a different user
);

return static function () use ($db): void {
    static $requests = 0;
    $requests++;

    $min = (int) ($_GET['min'] ?? 18);
    $users = $db->from(User::class)
        ->where(fn(User $u) => $u->age >= $min)
        ->orderBy(fn(User $u) => $u->id)
        ->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])
        ->toList();

    header('Content-Type: application/json');
    echo json_encode([
        'sapi' => PHP_SAPI,
        'worker' => defined('EYRIE_WORKER'),
        'pid' => getmypid(),
        'requests' => $requests,
        'cache' => $db->compiler->stats,
        'memory' => memory_get_usage(),
        'users' => $users,
    ]), "\n";
};
