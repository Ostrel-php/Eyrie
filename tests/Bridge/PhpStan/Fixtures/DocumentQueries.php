<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpStan\Fixtures;

use Eyrie\Document\DocumentStore;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Order;

/** Queries on documents written as in an application, valid or not. */
final class DocumentQueries
{
    /** @return list<mixed> */
    public function valid(DocumentStore $store, int $min): array
    {
        return $store->from(Order::class)
            ->where(static fn (Order $o) => array_any($o->lines, static fn (Line $l) => $l->quantity > $min))
            ->elements(static fn (Order $o) => $o->lines)
            ->where(static fn (Line $l, Order $o) => $o->paid && $l->quantity > $min)
            ->toList();
    }

    /** @return list<mixed> */
    public function untranslatable(DocumentStore $store): array
    {
        return $store->from(Order::class)
            ->where(static fn (Order $o) => 'France' === $o->customer->name)
            ->elements(static fn (Order $o) => $o->lines)
            ->where(static fn (Line $l) => 'A' === ucfirst($l->sku))
            ->toList();
    }
}
