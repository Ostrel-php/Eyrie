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
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Tests\Fixtures\Filters\LargeOrders;
use Eyrie\Tests\Fixtures\Filters\UsersOf;

/** Database::fromSql(), on the rows of docker/postgres/init.sql (ADR 0033). */
final class RawSqlIntegrationTest extends TestCase
{
    /** The best order of each user. */
    private const string BEST = <<<'SQL'
        WITH ranked AS (
            SELECT o.*, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY amount DESC) AS position FROM orders o WHERE amount > ?
        )
        SELECT * FROM ranked WHERE position = 1 -- the others are left out
        SQL;

    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
    }

    public function testTheOperatorsApplyToTheRowsOfTheSql(): void
    {
        $best = $this->database->fromSql(Order::class, self::BEST, [10]);

        self::assertSame([30, 120, 300], array_column($best->orderBy(static fn (Order $o) => $o->amount)->toList(), 'amount'));
        self::assertSame(3, $best->count());
        self::assertSame(['Alan', 'Ada'], $best->where(static fn (Order $o) => $o->amount > 100 && $o->user->age < 80)->orderByDescending(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->user->firstName)->toList());
        self::assertSame(['Ada'], array_map(static fn (Order $o) => $o->user->firstName, $best->where(static fn (Order $o) => 120 === $o->amount)->include(static fn (Order $o) => $o->user)->toList()));
        $page = $best->orderBy(static fn (Order $o) => $o->amount)->page(2);
        self::assertSame([300], array_column($best->orderBy(static fn (Order $o) => $o->amount)->page(2, $page->next)->items, 'amount'));
        self::assertSame(450, $best->sum(static fn (Order $o) => $o->amount));
        self::assertCount(3, iterator_to_array($best));
    }

    public function testAUnionAndTheCollectionsOfItsEntities(): void
    {
        $users = $this->database->fromSql(User::class, 'SELECT * FROM users WHERE id = ? UNION SELECT * FROM users WHERE age > ?;', [1, 80])
            ->include(static fn (User $u) => $u->orders)->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame([['Ada', 2], ['Grace', 0]], array_map(static fn (User $u) => [$u->firstName, \count($u->orders)], $users));
    }

    public function testTheSqlIsTheListOfAnotherQuery(): void
    {
        $best = $this->database->fromSql(Order::class, self::BEST, [100])->select(static fn (Order $o) => $o->user->id);

        self::assertSame(['Ada', 'Alan'], $this->database->from(User::class)->where(static fn (User $u) => \in_array($u->id, $best->toList(), true))->orderBy(static fn (User $u) => $u->id)->select(static fn (User $u) => $u->firstName)->toList());
    }

    public function testTheFiltersApply(): void
    {
        $filtered = $this->database->filtered(new LargeOrders(100), new UsersOf('GB'));
        $best = $filtered->fromSql(Order::class, self::BEST, [10]);

        self::assertSame([120, 300], array_column($best->orderBy(static fn (Order $o) => $o->amount)->toList(), 'amount'));
        self::assertSame(2, $filtered->fromSql(User::class, 'SELECT * FROM users', [])->count());
    }

    public function testSetBasedWritesChangeTheRowsThatTheSqlReturns(): void
    {
        $this->database->pdo->beginTransaction();
        try {
            self::assertSame(3, $this->database->fromSql(Order::class, self::BEST, [10])->update(static fn (Order $o) => ['amount' => 0]));
            self::assertSame([0, 0, 0, 10, 20, 80], $this->database->from(Order::class)->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList());
            self::assertSame(3, $this->database->fromSql(Order::class, 'SELECT * FROM orders WHERE amount = ?', [0])->delete());
        } finally {
            $this->database->pdo->rollBack();
        }
    }

    public function testAnArrayIsRefusedAsByFetchAll(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A value of type array cannot be sent to the database');
        $this->database->fromSql(User::class, 'SELECT * FROM users WHERE id = ?', [[1]])->toList();
    }

    public function testTheRowsCannotBeLocked(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('forUpdate() cannot lock the rows of fromSql()');
        $this->database->fromSql(User::class, 'SELECT * FROM users')->forUpdate();
    }
}
