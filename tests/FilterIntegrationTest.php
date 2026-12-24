<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Order;
use App\User;
use Eyrie\Database;
use Eyrie\Tests\Fixtures\Filters\LargeOrders;
use Eyrie\Tests\Fixtures\Filters\UsersOf;

/** The conditions of Database::filtered(). */
final class FilterIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
    }

    public function testQueriesMatchTheConditionOfTheFilter(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));

        self::assertSame(['Ada', 'Alan'], array_column($british->from(User::class)->orderBy(static fn (User $u) => $u->id)->toList(), 'firstName'));
        self::assertSame(['Alan'], array_column($british->from(User::class)->where(static fn (User $u) => $u->age > 40)->toList(), 'firstName'));
        self::assertSame(2, $british->from(User::class)->count());
        self::assertFalse($british->from(User::class)->any(static fn (User $u) => 'Grace' === $u->firstName));
        self::assertSame(77, $british->from(User::class)->sum(static fn (User $u) => $u->age));
        self::assertSame(['Ada'], array_column($british->from(User::class)->page(1)->items, 'firstName'));
    }

    public function testTheDatabaseGivenIsUnchanged(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));

        self::assertSame(5, $this->database->from(User::class)->count());
        self::assertSame(5, $british->unfiltered(UsersOf::class)->from(User::class)->count());
        self::assertSame(2, $british->from(User::class)->count());
    }

    public function testEachFilterHasItsOwnValues(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));
        $american = $this->database->filtered(new UsersOf('US'));

        self::assertSame(['Grace'], array_column($american->from(User::class)->toList(), 'firstName'));
        self::assertSame(2, $british->from(User::class)->count());
    }

    public function testFiltersAreCombined(): void
    {
        $filtered = $this->database->filtered(new UsersOf('GB'), new LargeOrders(100));

        self::assertSame([120, 300], $filtered->from(Order::class)->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList());
        self::assertSame(2, $filtered->from(User::class)->count());
    }

    public function testIncludedCollectionsAreFiltered(): void
    {
        $users = $this->database->filtered(new LargeOrders(100))->from(User::class)->include(static fn (User $u) => $u->orders)->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame([[120], [300], [], [], []], array_map(static fn (User $u) => array_column($u->orders, 'amount'), $users));
    }

    public function testGroupsAreFiltered(): void
    {
        $totals = $this->database->filtered(new LargeOrders(100))->from(Order::class)
            ->groupBy(static fn (Order $o) => $o->user->firstName, static fn (string $name, array $orders) => ['name' => $name, 'total' => array_sum(array_map(static fn (Order $o) => $o->amount, $orders))])
            ->toList();

        self::assertSame([['name' => 'Ada', 'total' => 120], ['name' => 'Alan', 'total' => 300]], $totals);
    }

    public function testSetBasedWritesAreFiltered(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));
        $this->database->pdo->beginTransaction();
        try {
            self::assertSame(2, $british->from(User::class)->update(static fn (User $u) => ['nickname' => 'brit']));
            self::assertSame(2, $this->database->from(User::class)->where(static fn (User $u) => 'brit' === $u->nickname)->count());
        } finally {
            $this->database->pdo->rollBack();
        }
    }

    public function testTheCopiesShareTheTransaction(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));

        $british->transaction(function () use ($british): void {
            self::assertTrue($this->database->pdo->inTransaction());
            $this->database->transaction(static fn () => $british->from(User::class)->count()); // a savepoint, in the same transaction
        });
        self::assertFalse($this->database->pdo->inTransaction());
    }

    public function testTheConditionIsInTheSql(): void
    {
        [$sql, $params] = $this->database->filtered(new UsersOf('FI'))->from(User::class)->toSql();

        self::assertStringContainsString('WHERE', $sql);
        self::assertContains('FI', $params);
    }
}
