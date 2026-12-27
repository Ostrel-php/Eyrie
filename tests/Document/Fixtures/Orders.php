<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\DocumentHydrator;
use MongoDB\Driver\BulkWrite;

/** Orders of every kind, always the same ones: the results of MongoDB are compared with the ones of PHP on them. */
final class Orders
{
    /** @return list<Order> */
    public static function insert(DocumentStore $store): array
    {
        mt_srand(3);
        $orders = array_map(self::order(...), range(1, 400));
        $bulk = new BulkWrite();
        foreach ($orders as $order) {
            // half of the null values are in the document, as another application may write them
            $document = array_filter(DocumentHydrator::row($order, DocumentMetadata::for(Order::class)->fields), static fn (mixed $value) => null !== $value || 0 === mt_rand(0, 1));
            $bulk->insert($document);
        }
        $store->connection->manager->executeBulkWrite('eyrie_tests.orders', $bulk);

        return $orders;
    }

    private static function order(int $id): Order
    {
        $order = new Order();
        $order->id = $id;
        $order->number = 'N'.$id;
        $order->note = self::pick([null, '', 'ada', 'Ada', 'été', 'ÉTÉ', 'a.c', 'abc', "x\ny", '$number', '100%', 'a_c', "l'eau", 'z#z', 'a\\b', ' d ']);
        $order->total = mt_rand(-5, 20);
        $order->discount = self::pick([null, 0, 1, 5, 10]);
        $order->paid = (bool) mt_rand(0, 1);
        $order->status = self::pick(Status::cases());
        $order->createdAt = new \DateTimeImmutable('2026-01-01')->modify('+'.mt_rand(0, 60 * 24 * 90).' minutes');
        $order->paidAt = self::pick([null, $order->createdAt->modify('+2 days'), $order->createdAt->modify('+40 days')]);
        $order->shipping = new Address(self::pick(['Paris', 'Rome']), self::pick([null, '75001', '00100', 'ada']));
        $order->billing = self::pick([null, new Address('Paris'), new Address('Rome', '00100')]);
        for ($i = mt_rand(0, 4); 0 < $i; --$i) {
            $order->lines[] = new Line(self::pick(['A', 'B', 'C', '$total', 'É']), mt_rand(1, 6), mt_rand(1, 6), mt_rand(1, 9) / 2, self::pick([null, 'fragile', '']), self::pick([[], [1], [1, 2], [5, 9]]));
        }
        $order->tags = self::pick([[], ['php'], ['go', 'php'], ['sql'], ['$x', 'PHP']]);
        $order->customer = self::pick([null, new Customer(1), new Customer(2)]);

        return $order;
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $values
     *
     * @return T
     */
    private static function pick(array $values): mixed
    {
        return $values[mt_rand(0, \count($values) - 1)];
    }
}
