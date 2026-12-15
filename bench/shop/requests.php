<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * The requests of each scenario, the same for both applications: the seed is fixed. Identifiers follow the volumes of
 * data/seed.sql, read from the database.
 *
 * @return array<string, Closure(Random\Randomizer): array{0: string, 1: string, 2?: string}> method, path, body
 */

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', 'shop');
/** @var array{products: int, customers: int, orders: int} $max */
$max = $pdo->query('SELECT (SELECT MAX(id) FROM products) AS products, (SELECT MAX(id) FROM customers) AS customers, (SELECT MAX(id) FROM orders) AS orders')->fetch(PDO::FETCH_ASSOC);
$json = static fn (array $data): string => json_encode($data, \JSON_THROW_ON_ERROR);

return [
    'Symfony alone' => static fn () => ['GET', '/ping'],
    'Order with customer, lines and products' => static fn (Random\Randomizer $r) => ['GET', '/orders/'.$r->getInt(1, $max['orders'])],
    'Export 500 orders with lines and products' => static fn (Random\Randomizer $r) => ['GET', '/orders?after='.$r->getInt(0, $max['orders'] - 500)],
    'Product with categories, rating and reviews' => static fn (Random\Randomizer $r) => ['GET', '/products/'.$r->getInt(1, $max['products'])],
    'Orders of a customer' => static fn (Random\Randomizer $r) => ['GET', '/customers/'.$r->getInt(1, $max['customers']).'/orders'],
    'Products of a category, paginated' => static fn (Random\Randomizer $r) => ['GET', '/products?category='.$r->getInt(51, 500).'&maxPrice='.$r->getInt(20_000, 100_000).'&page='.$r->getInt(1, 5)],
    'All categories with their number of products' => static fn () => ['GET', '/categories'],
    'Search in the product names' => static fn (Random\Randomizer $r) => ['GET', '/products?search='.['chair', 'blue lamp', 'vase', 'smart desk', 'CLOCK'][$r->getInt(0, 4)].'&page='.$r->getInt(1, 10)],
    'Sales of a month by status' => static fn (Random\Randomizer $r) => ['GET', sprintf('/sales?from=2025-%02d-01&to=2025-%02d-01', $m = $r->getInt(1, 11), $m + 1)],
    'Ten best sellers of a month' => static fn (Random\Randomizer $r) => ['GET', sprintf('/best-sellers?from=2025-%02d-01&to=2025-%02d-01', $m = $r->getInt(1, 11), $m + 1)],
    'Sales of six months by month' => static fn (Random\Randomizer $r) => ['GET', sprintf('/sales-by-month?from=2025-%02d-01&to=2025-%02d-01', $m = $r->getInt(1, 6), $m + 6)],
    'Change a price' => static fn (Random\Randomizer $r) => ['PATCH', '/products/'.$r->getInt(1, $max['products']).'?price='.$r->getInt(500, 100_000)],
    'Place an order of 3 products' => static fn (Random\Randomizer $r) => ['POST', '/customers/'.$r->getInt(1, $max['customers']).'/orders', $json([$r->getInt(1, $max['products']) => 1, $r->getInt(1, $max['products']) => 2, $r->getInt(1, $max['products']) => 3])],
    'Import 200 reviews' => static fn (Random\Randomizer $r) => ['POST', '/products/'.$r->getInt(1, $max['products']).'/reviews', $json(array_map(static fn (int $i) => ['customer' => $r->getInt(1, $max['customers']), 'rating' => 1 + $i % 5, 'comment' => "Imported $i"], range(1, 200)))],
];
