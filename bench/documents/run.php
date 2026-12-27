<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Eyrie against Doctrine MongoDB ODM on the same collections: make bench-documents

use Bench\Documents as E;
use Bench\Documents\Doctrine as D;
use Doctrine\ODM\MongoDB\Configuration;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Mapping\Driver\AttributeDriver;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Indexes;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

require __DIR__.'/vendor/autoload.php';

const DATABASE = 'eyrie_bench';
const CUSTOMERS = 2_000;
const ORDERS = 10_000;

$client = new Client((string) getenv('MONGODB_URL'), driverOptions: ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
seed($client);

$eyrie = new DocumentStore($client->getManager(), DATABASE, sys_get_temp_dir().'/eyrie-bench-documents', autoReload: false);
new Indexes($eyrie, [__DIR__.'/src'])->create();

// Doctrine in production: metadata cache, hydrators generated once, native lazy objects
$generated = sys_get_temp_dir().'/eyrie-bench-documents-doctrine';
is_dir($generated) || mkdir($generated);
$config = new Configuration();
$config->setMetadataDriverImpl(new AttributeDriver([__DIR__.'/src/Doctrine']));
$config->setMetadataCache(new ArrayAdapter());
$config->setHydratorDir($generated);
$config->setHydratorNamespace('Hydrators');
$config->setAutoGenerateHydratorClasses(Configuration::AUTOGENERATE_FILE_NOT_EXISTS);
$config->setUseNativeLazyObject(true);
$config->setDefaultDB(DATABASE);
$dm = DocumentManager::create($client, $config);

$min = 5_000;
$scenarios = [
    'Build a query (no database)' => [
        5_000,
        static fn () => $eyrie->from(E\Order::class)->where(static fn (E\Order $o) => $o->total >= $min)->orderBy(static fn (E\Order $o) => $o->id)->take(100)->toCommand(),
        static fn () => $dm->createQueryBuilder(D\Order::class)->field('total')->gte($min)->sort('id')->limit(100)->getQuery()->getQuery(),
    ],
    'Read 1,000 documents' => [
        100,
        static fn () => $eyrie->from(E\Order::class)->where(static fn (E\Order $o) => $o->total >= $min)->orderBy(static fn (E\Order $o) => $o->id)->take(1_000)->toList(),
        // reading the lines initializes the collections, which Eyrie returns loaded
        static function () use ($dm, $min): array {
            $orders = $dm->createQueryBuilder(D\Order::class)->field('total')->gte($min)->sort('id')->limit(1_000)->getQuery()->toArray();
            foreach ($orders as $order) {
                $order->lines->toArray();
            }

            return $orders;
        },
    ],
    'Read 1,000 DTOs (Doctrine: arrays, mapped by hand)' => [
        100,
        static fn () => $eyrie->from(E\Order::class)->where(static fn (E\Order $o) => $o->total >= $min)->orderBy(static fn (E\Order $o) => $o->id)->take(1_000)
            ->select(static fn (E\Order $o) => new E\OrderView($o->id, $o->total, $o->shipping->city))->toList(),
        static fn () => array_map(
            static fn (array $o) => new E\OrderView($o['_id'], $o['total'], $o['shipping']['city']),
            $dm->createQueryBuilder(D\Order::class)->select('total', 'shipping.city')->hydrate(false)->field('total')->gte($min)->sort('id')->limit(1_000)->getQuery()->toArray(),
        ),
    ],
    'Read 1,000 orders with their customer' => [
        100,
        static fn () => $eyrie->from(E\Order::class)->orderBy(static fn (E\Order $o) => $o->id)->take(1_000)->include(static fn (E\Order $o) => $o->customer)->toList(),
        static function () use ($dm): array {
            $orders = $dm->createQueryBuilder(D\Order::class)->field('customer')->prime(true)->sort('id')->limit(1_000)->getQuery()->toArray();
            foreach ($orders as $order) {
                $order->lines->toArray();
            }

            return $orders;
        },
    ],
    'Filter on the elements of a list' => [
        100,
        static fn () => $eyrie->from(E\Order::class)->where(static fn (E\Order $o) => array_any($o->lines, static fn (E\Line $l) => 'SKU7' === $l->sku && $l->quantity > 3))->toList(),
        static function () use ($dm): array {
            $qb = $dm->createQueryBuilder(D\Order::class);
            $orders = $qb->field('lines')->elemMatch($qb->expr()->field('sku')->equals('SKU7')->field('quantity')->gt(3))->getQuery()->toArray();
            foreach ($orders as $order) {
                $order->lines->toArray();
            }

            return $orders;
        },
    ],
    'Ten best sellers' => [
        30,
        static fn () => $eyrie->from(E\Order::class)->elements(static fn (E\Order $o) => $o->lines)
            ->groupBy(static fn (E\Line $l) => $l->sku, static fn (string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))])
            ->orderByDescending(static fn (array $group) => $group['sold'])->take(10)->toList(),
        static function () use ($dm): array {
            $builder = $dm->createAggregationBuilder(D\Order::class);
            $builder->unwind('$lines')
                ->group()->field('id')->expression('$lines.sku')->field('sold')->sum('$lines.quantity')
                ->sort('sold', 'desc')
                ->limit(10);

            return $builder->getAggregation()->getIterator()->toArray();
        },
    ],
    'Insert 1,000 documents' => [
        30,
        static fn () => $eyrie->insert(...array_map(static fn (int $i) => new E\Product("N$i", "New $i", $i), range(1, 1_000))),
        static function () use ($dm): void {
            foreach (range(1, 1_000) as $i) {
                $product = new D\Product();
                [$product->sku, $product->name, $product->price] = ["N$i", "New $i", $i];
                $dm->persist($product);
            }
            $dm->flush();
        },
    ],
    'Update 1,000 documents (both in one command)' => [
        30,
        static fn () => $eyrie->from(E\Order::class)->where(static fn (E\Order $o) => $o->id <= 1_000)->update(static fn (E\Order $o) => ['total' => $o->total + 1]),
        static fn () => $dm->createQueryBuilder(D\Order::class)->updateMany()->field('id')->lte(1_000)->field('total')->inc(1)->getQuery()->execute()->getMatchedCount(),
    ],
    'Change 10 of 1,000 loaded documents, then save' => [
        30,
        static function () use ($eyrie): void {
            $orders = array_slice($eyrie->from(E\Order::class)->where(static fn (E\Order $o) => $o->id <= 1_000)->toList(), 0, 10);
            $changes = $eyrie->track(...$orders);
            foreach ($orders as $order) {
                $order->total = random_int(1, 1_000_000);
            }
            $changes->save();
        },
        static function () use ($dm): void {
            $orders = $dm->createQueryBuilder(D\Order::class)->field('id')->lte(1_000)->getQuery()->toArray();
            foreach (array_slice($orders, 0, 10) as $order) {
                $order->total = random_int(1, 1_000_000);
            }
            $dm->flush();
        },
    ],
];

printf("%-54s %12s %12s %8s %14s %14s\n", 'Scenario ('.number_format(ORDERS).' orders of 3 lines)', 'Eyrie', 'Doctrine', 'Ratio', 'Eyrie memory', 'Doctrine mem.');
foreach ($scenarios as $name => [$iterations, $eyrieRun, $doctrineRun]) {
    // both sides must do the same work: same results, same number of changed documents
    $eyrieResult = $eyrieRun();
    $doctrineResult = $doctrineRun();
    $dm->clear();
    if (null !== $doctrineResult && summary($eyrieResult) !== summary($doctrineResult)) {
        throw new LogicException(sprintf('%s: Eyrie returned %s, Doctrine %s', $name, summary($eyrieResult), summary($doctrineResult)));
    }
    [[$eyrieTime, $eyrieMemory], [$doctrineTime, $doctrineMemory]] = measure($iterations, [$eyrieRun, $doctrineRun], [static fn () => null, $dm->clear(...)]);
    printf(
        "%-54s %9.3f ms %9.3f ms %7.1fx %11.1f KB %11.1f KB\n",
        $name, $eyrieTime, $doctrineTime, $doctrineTime / $eyrieTime, $eyrieMemory / 1024, $doctrineMemory / 1024,
    );
}
$client->dropDatabase(DATABASE);

/** What both sides must have in common: the sum of the quantities sold, the keys of the documents, or a number. */
function summary(mixed $result): string
{
    if (!is_array($result)) {
        return (string) $result;
    }
    if (isset($result['aggregate']) || isset($result['find']) || isset($result['query'])) {
        return 'a query';
    }
    $keys = array_map(static fn (mixed $r) => is_array($r) ? $r['sold'] : $r->id, array_values($result));
    sort($keys);

    return count($keys).' results: '.md5(implode(',', $keys));
}

/**
 * Median time of one run, and the peak memory of one run above the memory before it, for each side.
 * The sides alternate at every iteration, so that none inherits the effects of the other on the database.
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

function seed(Client $client): void
{
    $manager = $client->getManager();
    $manager->executeCommand(DATABASE, new Command(['dropDatabase' => 1]));
    $customers = array_map(static fn (int $i) => new ObjectId(sprintf('%024x', $i)), range(1, CUSTOMERS));
    $bulk = new BulkWrite();
    foreach ($customers as $i => $id) {
        $bulk->insert(['_id' => $id, 'email' => "customer$i@example.com", 'country' => ['FR', 'BE', 'DE'][$i % 3]]);
    }
    $manager->executeBulkWrite(DATABASE.'.customers', $bulk);
    $bulk = new BulkWrite();
    for ($i = 1; $i <= ORDERS; ++$i) {
        $lines = array_map(static fn (int $n) => ['sku' => 'SKU'.($i * $n) % 97, 'quantity' => 1 + ($i + $n) % 5, 'price' => 100 * $n], [1, 2, 3]);
        $bulk->insert([
            '_id' => $i, 'customer' => $customers[$i % CUSTOMERS], 'shipping' => ['city' => 'City'.$i % 50, 'country' => 'FR'], 'lines' => $lines,
            'total' => ($i * 37) % 20_000, ...(0 === $i % 4 ? [] : ['note' => "Note $i"]), 'createdAt' => new UTCDateTime(1_767_225_600_000 + $i * 60_000),
        ]);
    }
    $manager->executeBulkWrite(DATABASE.'.orders', $bulk);
}
