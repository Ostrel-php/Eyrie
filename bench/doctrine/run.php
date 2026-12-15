<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Eyrie against Doctrine ORM on the same PostgreSQL tables: make bench

use App\Country;
use App\Order;
use App\User;
use Bench\Doctrine as D;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Eyrie\Database;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

require __DIR__.'/vendor/autoload.php';

const USERS = 10_000;
const ORDERS_PER_USER = 5;

$dsn = (string) getenv('DB_DSN');
$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'));
seed($pdo);
$pdo->exec('SET search_path TO bench');
$eyrie = new Database($pdo, sys_get_temp_dir().'/eyrie-bench-doctrine', autoReload: false);

// Doctrine with its recommended production setup: metadata and query caches, native lazy objects
$config = new Configuration();
$config->setMetadataDriverImpl(new AttributeDriver([__DIR__.'/src']));
$config->setMetadataCache(new ArrayAdapter());
$config->setQueryCache(new ArrayAdapter());
$config->enableNativeLazyObjects(true);
preg_match('/host=([^;]+).*dbname=([^;]+)/', $dsn, $m);
$connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => $m[1], 'dbname' => $m[2], 'user' => getenv('DB_USER'), 'password' => getenv('DB_PASSWORD')], $config);
$connection->executeStatement('SET search_path TO bench');
$em = new EntityManager($connection, $config);

$min = 18;
$scenarios = [
    'Build a query (no database)' => [
        5_000,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->age >= $min)->orderBy(static fn (User $u) => $u->id)->take(100)->toSql(),
        static fn () => $em->createQueryBuilder()->select('u')->from(D\User::class, 'u')->where('u.age >= :min')->setParameter('min', $min)->orderBy('u.id')->setMaxResults(100)->getQuery()->getSQL(),
    ],
    'Read 1,000 entities' => [
        100,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->age >= $min)->orderBy(static fn (User $u) => $u->id)->take(1_000)->toList(),
        static fn () => $em->createQuery('SELECT u FROM '.D\User::class.' u WHERE u.age >= :min ORDER BY u.id')->setParameter('min', $min)->setMaxResults(1_000)->getResult(),
    ],
    'Read 1,000 DTOs' => [
        100,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->age >= $min)->orderBy(static fn (User $u) => $u->id)->take(1_000)
            ->select(static fn (User $u) => new D\UserView($u->id, $u->email, $u->firstName))->toList(),
        static fn () => $em->createQuery('SELECT NEW '.D\UserView::class.'(u.id, u.email, u.firstName) FROM '.D\User::class.' u WHERE u.age >= :min ORDER BY u.id')->setParameter('min', $min)->setMaxResults(1_000)->getResult(),
    ],
    'Read 200 users with their orders' => [
        100,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->id <= 200)->include(static fn (User $u) => $u->orders)->toList(),
        static fn () => $em->createQuery('SELECT u, o FROM '.D\User::class.' u LEFT JOIN u.orders o WHERE u.id <= 200')->getResult(),
    ],
    'Read 1,000 orders with user and country' => [
        100,
        static fn () => $eyrie->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->take(1_000)->include(static fn (Order $o) => $o->user->country)->toList(),
        static fn () => $em->createQuery('SELECT o, u, c FROM '.D\Order::class.' o JOIN o.user u LEFT JOIN u.country c ORDER BY o.id')->setMaxResults(1_000)->getResult(),
    ],
    'Filter on a collection (users with an order > 900)' => [
        100,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount > 900))->toList(),
        static fn () => $em->createQuery('SELECT u FROM '.D\User::class.' u WHERE EXISTS (SELECT 1 FROM '.D\Order::class.' o WHERE o.user = u AND o.amount > 900)')->getResult(),
    ],
    'Insert 1,000 entities' => [
        30,
        static fn () => $eyrie->insert(...array_map(static fn (int $i) => new Country("N$i", "New $i"), range(1, 1_000))),
        static function () use ($em): void {
            foreach (range(1, 1_000) as $i) {
                $country = new D\Country();
                [$country->code, $country->name] = ["N$i", "New $i"];
                $em->persist($country);
            }
            $em->flush();
        },
    ],
    'Update 1,000 rows (Eyrie set-based, Doctrine load and flush)' => [
        30,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->id <= 1_000)->update(static fn (User $u) => ['nickname' => 'bench']),
        static function () use ($em): void {
            foreach ($em->createQuery('SELECT u FROM '.D\User::class.' u WHERE u.id <= 1000')->getResult() as $user) {
                $user->nickname = 'bench';
            }
            $em->flush();
        },
    ],
    'Update 1,000 rows (both set-based)' => [
        30,
        static fn () => $eyrie->from(User::class)->where(static fn (User $u) => $u->id <= 1_000)->update(static fn (User $u) => ['nickname' => 'bench']),
        static fn () => $em->createQuery('UPDATE '.D\User::class." u SET u.nickname = 'bench' WHERE u.id <= 1000")->execute(),
    ],
    'Change 10 of 1,000 loaded entities, then save' => [
        30,
        static function () use ($eyrie): void {
            $users = $eyrie->from(User::class)->where(static fn (User $u) => $u->id <= 1_000)->toList();
            $changes = $eyrie->track(...array_slice($users, 0, 10));
            foreach (array_slice($users, 0, 10) as $user) {
                $user->age = 30;
            }
            $changes->save();
        },
        static function () use ($em): void {
            $users = $em->createQuery('SELECT u FROM '.D\User::class.' u WHERE u.id <= 1000')->getResult();
            foreach (array_slice($users, 0, 10) as $user) {
                $user->age = 30;
            }
            $em->flush();
        },
    ],
];

printf("%-62s %12s %12s %8s %14s %14s\n", 'Scenario ('.number_format(USERS).' users, '.number_format(USERS * ORDERS_PER_USER).' orders)', 'Eyrie', 'Doctrine', 'Ratio', 'Eyrie memory', 'Doctrine mem.');
foreach ($scenarios as $name => [$iterations, $eyrieRun, $doctrineRun]) {
    // both sides must do the same work: same number of results, same number of changed rows
    $eyrieResult = $eyrieRun();
    $doctrineResult = $doctrineRun();
    $em->clear();
    $size = static fn (mixed $result): ?int => is_array($result) ? count($result) : (is_int($result) ? $result : null);
    if (null !== $size($doctrineResult) && $size($eyrieResult) !== $size($doctrineResult)) {
        throw new LogicException(sprintf('%s: Eyrie returned %s, Doctrine %s', $name, var_export($size($eyrieResult), true), var_export($size($doctrineResult), true)));
    }
    [[$eyrieTime, $eyrieMemory], [$doctrineTime, $doctrineMemory]] = measure($iterations, [$eyrieRun, $doctrineRun], [static fn () => null, $em->clear(...)]);
    printf(
        "%-62s %9.3f ms %9.3f ms %7.1fx %11.1f KB %11.1f KB\n",
        $name, $eyrieTime, $doctrineTime, $doctrineTime / $eyrieTime, $eyrieMemory / 1024, $doctrineMemory / 1024,
    );
}

/**
 * Median time of one run, and the peak memory of one run above the memory before it, for each side.
 * The sides alternate at every iteration: a side measured after the other would inherit its effects
 * on the database (dead row versions after updates, caches).
 *
 * @param array{Closure, Closure} $runs
 * @param array{Closure, Closure} $endOfRequest called after each run: a new HTTP request starts with an empty identity map
 *
 * @return array{array{float, int}, array{float, int}}
 */
function measure(int $iterations, array $runs, array $endOfRequest): array
{
    $results = [];
    foreach ([0, 1] as $side) {
        for ($i = 0; $i < 3; ++$i) { // warm-up: caches, autoload, metadata
            $runs[$side]();
            $endOfRequest[$side]();
        }
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $runs[$side]();
        $results[$side] = [[], memory_get_peak_usage() - $before];
        $endOfRequest[$side]();
    }
    for ($i = 0; $i < $iterations; ++$i) {
        foreach (0 === $i % 2 ? [0, 1] : [1, 0] as $side) {
            $start = hrtime(true);
            $runs[$side]();
            $results[$side][0][] = hrtime(true) - $start;
            $endOfRequest[$side]();
        }
    }
    foreach ($results as $side => [$times, $memory]) {
        sort($times);
        $results[$side] = [$times[intdiv($iterations, 2)] / 1e6, $memory]; // median: less sensitive to the noise of a shared machine
    }

    return [$results[0], $results[1]];
}

function seed(PDO $pdo): void
{
    $users = USERS;
    $orders = USERS * ORDERS_PER_USER;
    $pdo->exec(<<<SQL
        DROP SCHEMA IF EXISTS bench CASCADE;
        CREATE SCHEMA bench;
        CREATE TABLE bench.countries (id SERIAL PRIMARY KEY, code TEXT NOT NULL, name TEXT NOT NULL);
        INSERT INTO bench.countries (code, name) SELECT 'C' || i, 'Country ' || i FROM generate_series(1, 50) AS i;
        CREATE TABLE bench.users (
            id SERIAL PRIMARY KEY, email TEXT NOT NULL, first_name TEXT NOT NULL, last_name TEXT NOT NULL, age INT NOT NULL,
            status TEXT NOT NULL, nickname TEXT NULL, created_at TIMESTAMPTZ NOT NULL, country_id INT NULL REFERENCES bench.countries (id)
        );
        INSERT INTO bench.users (email, first_name, last_name, age, status, nickname, created_at, country_id)
        SELECT 'user' || i || '@example.com', 'First' || i, 'Last' || i, 10 + i % 70, (ARRAY['active', 'disabled', 'pending'])[1 + i % 3],
               CASE WHEN i % 4 = 0 THEN NULL ELSE 'nick' || i END, '2026-01-01'::timestamptz + (i || ' minutes')::interval,
               CASE WHEN i % 10 = 0 THEN NULL ELSE 1 + i % 50 END
        FROM generate_series(1, {$users}) AS i;
        CREATE TABLE bench.orders (id SERIAL PRIMARY KEY, user_id INT NOT NULL REFERENCES bench.users (id), amount INT NOT NULL, placed_at TIMESTAMPTZ NOT NULL);
        INSERT INTO bench.orders (user_id, amount, placed_at)
        SELECT 1 + i % {$users}, (i * 37) % 1000, '2026-01-01'::timestamptz + (i || ' minutes')::interval FROM generate_series(1, {$orders}) AS i;
        CREATE INDEX ON bench.orders (user_id);
        ANALYZE;
        SQL);
}
