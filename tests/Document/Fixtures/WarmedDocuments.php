<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\DocumentStore;

/** Queries written as in an application, for the cache warmer. */
final readonly class WarmedDocuments
{
    public function __construct(private DocumentStore $store)
    {
    }

    /** @return list<array<string, mixed>> the commands */
    public function commands(int $min): array
    {
        return [
            $this->store->from(Order::class)
                ->where(static fn (Order $o) => $o->total > $min)
                ->orderBy(static fn (Order $o) => $o->createdAt)
                ->toCommand(),
            $this->store->from(Order::class)
                ->elements(static fn (Order $o) => $o->lines)
                ->where(static fn (Line $l, Order $o) => $l->quantity > $min && $o->paid)
                ->orderByDescending(static fn (Line $l) => $l->quantity)
                ->select(static fn (Line $l) => $l->sku)
                ->toCommand(),
            $this->store->from(Order::class)
                ->elements(static fn (Order $o) => $o->lines)
                ->groupBy(
                    static fn (Line $l) => $l->sku,
                    static fn (string $sku, array $lines) => ['sku' => $sku, 'count' => \count($lines)],
                )
                ->where(static fn (array $group) => $group['count'] > $min)
                ->toCommand(),
        ];
    }
}
