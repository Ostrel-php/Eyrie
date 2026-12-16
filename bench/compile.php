<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Cost of building a query (closure -> SQL + parameters), without running it.
// docker compose run --rm php php bench/compile.php

use App\User;
use App\UserStatus;
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$pdo = static fn (): PDO => throw new LogicException('The statements are not run'); // translated for PostgreSQL
$dir = sys_get_temp_dir().'/eyrie-bench';
$build = static function (Database $db, int $min): array {
    $statuses = [UserStatus::Active, UserStatus::Pending];

    return $db->from(User::class)
        ->where(static fn (User $u) => $u->age >= $min && null !== $u->nickname)
        ->where(static fn (User $u) => in_array($u->status, $statuses, true))
        ->orderByDescending(static fn (User $u) => $u->createdAt)
        ->select(static fn (User $u) => ['id' => $u->id, 'email' => strtolower($u->email)])
        ->take(20)
        ->toSql();
};
$bench = static function (string $label, int $n, Closure $fn): void {
    $fn(0); // warm-up (autoload, metadata)
    $t = hrtime(true);
    for ($i = 1; $i <= $n; ++$i) {
        $fn($i);
    }
    printf("%-48s %8.1f µs/query\n", $label, (hrtime(true) - $t) / $n / 1000);
};
$clear = static fn () => array_map(unlink(...), glob("$dir/*") ?: []);

$bench('Baseline: hand-written SQL', 100_000, static function (int $i): array {
    $statuses = ['active', 'pending'];

    return ['SELECT t0."id", LOWER(t0."email") FROM "users" t0 WHERE ((t0."age" >= ?) AND (t0."nickname" IS NOT NULL)) AND (t0."status" IN (?, ?)) ORDER BY t0."created_at" DESC LIMIT 20', [$i, ...$statuses]];
});

$db = new Database($pdo, $dir);
$build($db, 0);
// opcache skips files modified less than 2 s ago (opcache.file_update_protection): simulate a cache already in place
array_map(static fn (string $f) => touch($f, time() - 60), glob("$dir/*.php") ?: []);
$bench('Worker: memory cache', 100_000, static fn (int $i) => $build($db, $i));

$bench('FPM: file cache + opcache (new process)', 20_000, static fn (int $i) => $build(new Database($pdo, $dir), $i));
$bench('FPM, autoReload disabled (production)', 20_000, static fn (int $i) => $build(new Database($pdo, $dir, autoReload: false), $i));

$bench('Cold: parsing + translation + write', 200, static function (int $i) use ($build, $pdo, $dir, $clear): void {
    $clear();
    $build(new Database($pdo, $dir), $i);
});
$clear();
