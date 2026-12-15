<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use App\Order;
use App\User;
use Eyrie\Database;

/** Queries written as in an application, for the cache warmer. */
final readonly class WarmedQueries
{
    public function __construct(private Database $db)
    {
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function adults(int $min): array
    {
        return $this->db->from(User::class)->where(static fn (User $u) => $u->age >= $min)->orderBy(static fn (User $u) => $u->id)->toSql();
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function emails(): array
    {
        return $this->db->from(User::class)->select(static fn (User $u) => ['email' => $u->email])->toSql();
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function ordersByUser(): array
    {
        return $this->db->from(Order::class)->groupBy(
            static fn (Order $o) => $o->user->id,
            static fn (int $user, array $orders) => [$user, \count($orders)],
        )
            ->where(static fn (array $group) => $group[1] > 1)
            ->orderByDescending(static fn (array $group) => $group[1])
            ->toSql();
    }

    /**
     * Not a query: a closure on another kind of object is left alone.
     *
     * @return list<\Closure>
     */
    public function notAQuery(): array
    {
        return new Filter()->where(static fn (\stdClass $s) => true);
    }
}
