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
use App\UserStatus;
use Eyrie\Database;
use Eyrie\Query;

/** Aggregates against PostgreSQL, checked against the same closures run in PHP on the loaded entities. */
final class AggregateIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
    }

    public function testAnAggregateNeedsAValueOfTheDatabase(): void
    {
        $value = 5;
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('An aggregate needs a single value');
        $this->database->from(Order::class)->sum(static fn (Order $o) => $value);
    }

    public function testCountAndAny(): void
    {
        $users = $this->database->from(User::class)->toList();
        $min = 20;

        self::assertSame(\count(array_filter($users, static fn (User $u) => $u->age > $min)), $this->database->from(User::class)->where(static fn (User $u) => $u->age > $min)->count());
        self::assertSame(2, $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id)->skip(3)->take(10)->count());
        self::assertTrue($this->database->from(Order::class)->any(static fn (Order $o) => $o->amount > 250));
        self::assertFalse($this->database->from(Order::class)->any(static fn (Order $o) => $o->amount > 1_000));
        self::assertTrue($this->database->from(Order::class)->any());
    }

    public function testSumAverageMinMax(): void
    {
        $orders = $this->database->from(Order::class)->toList();
        $users = $this->database->from(User::class)->toList();

        self::assertSame(array_sum(array_column($orders, 'amount')), $this->database->from(Order::class)->sum(static fn (Order $o) => $o->amount));
        self::assertSame(0, $this->database->from(Order::class)->where(static fn (Order $o) => $o->amount > 9_999)->sum(static fn (Order $o) => $o->amount), 'as array_sum([])');
        self::assertSame(420, $this->database->from(Order::class)->orderByDescending(static fn (Order $o) => $o->amount)->take(2)->sum(static fn (Order $o) => $o->amount));
        self::assertEqualsWithDelta(array_sum(array_column($users, 'age')) / \count($users), $this->database->from(User::class)->average(static fn (User $u) => $u->age), 0.0001);
        self::assertNull($this->database->from(User::class)->where(static fn (User $u) => $u->age > 200)->average(static fn (User $u) => $u->age));
        self::assertSame(max(0, ...array_column($orders, 'amount')), $this->database->from(Order::class)->max(static fn (Order $o) => $o->amount));
        self::assertEquals(new \DateTimeImmutable('2025-11-20 08:00:00+00'), $this->database->from(User::class)->min(static fn (User $u) => $u->createdAt), 'a property keeps its PHP type');
        self::assertNull($this->database->from(Order::class)->where(static fn (Order $o) => $o->amount < 0)->max(static fn (Order $o) => $o->amount));
    }

    public function testGroupByMatchesPhp(): void
    {
        $this->assertGroupByMatchesPhp(
            $this->database->from(Order::class),
            $this->database->from(Order::class)->include(static fn (Order $o) => $o->user->country)->toList(),
            static fn (Order $o) => $o->user->country?->code,
            static fn (?string $country, array $orders) => [
                'country' => $country,
                'orders' => \count($orders),
                'total' => array_sum(array_column($orders, 'amount')),
                'largest' => max(array_map(static fn (Order $o) => $o->amount, $orders)),
                'smallest' => min(array_map(static fn (Order $o) => $o->amount * 2, $orders)),
            ],
        );
    }

    public function testGroupByAnEnumWithAFilter(): void
    {
        $min = 18;
        $this->assertGroupByMatchesPhp(
            $this->database->from(User::class)->where(static fn (User $u) => $u->age >= $min),
            array_values(array_filter($this->database->from(User::class)->toList(), static fn (User $u) => $u->age >= $min)),
            static fn (User $u) => $u->status,
            static fn (UserStatus $status, array $users) => ['status' => $status, 'users' => \count($users), 'oldest' => max(array_column($users, 'age'))],
        );
    }

    public function testGroupedValuesKeepTheirPhpType(): void
    {
        $query = $this->database->from(Order::class)->where(static fn (Order $o) => 'Ada' === $o->user->firstName);
        $group = $query->groupBy(
            static fn (Order $o) => $o->user->id,
            static fn (int $user, array $orders) => [
                'total' => array_sum(array_column($orders, 'amount')),
                'double' => array_sum(array_map(static fn (Order $o) => $o->amount * 2, $orders)),
                'half' => array_sum(array_map(static fn (Order $o) => $o->amount * 0.5, $orders)),
                'last' => max(array_map(static fn (Order $o) => $o->placedAt, $orders)),
            ],
        )->first();

        // the sum of a BIGINT is a NUMERIC, that PDO returns as a string
        self::assertEquals(['total' => 200, 'double' => 400, 'half' => 100.0, 'last' => new \DateTimeImmutable('2026-04-01 10:00:00+00')], $group);
        self::assertSame(['integer', 'integer', 'double'], [\gettype($group['total'] ?? null), \gettype($group['double'] ?? null), \gettype($group['half'] ?? null)]);
    }

    public function testSumOfNullValuesIsZero(): void
    {
        $rows = $this->database->from(User::class)->include(static fn (User $u) => $u->country)->orderBy(static fn (User $u) => $u->id)->toList();
        $this->assertGroupByMatchesPhp(
            $this->database->from(User::class),
            $rows,
            static fn (User $u) => $u->id,
            static fn (int $id, array $users) => [$id, array_sum(array_map(static fn (User $u) => $u->country?->id, $users))],
        );
    }

    /**
     * Groups the rows in memory, ordered by key as groupBy() does, runs the result closure on each group,
     * and compares with groupBy() on the query.
     *
     * @template T of object
     * @template K
     * @template S
     *
     * @param Query<T, T>                       $query
     * @param list<T>                           $rows   the rows of the query, loaded with the relations the closures read
     * @param \Closure(T): K                    $key
     * @param \Closure(K, non-empty-list<T>): S $result
     */
    private function assertGroupByMatchesPhp(Query $query, array $rows, \Closure $key, \Closure $result): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $k = $key($row);
            $groups[match (true) {
                $k instanceof \BackedEnum => $k->value,
                \is_scalar($k), null === $k => (string) $k,
                default => throw new \LogicException('Unsupported key'),
            }][] = $row;
        }
        ksort($groups);

        self::assertSame(array_values(array_map(static fn (array $group) => $result($key($group[0]), $group), $groups)), $query->groupBy($key, $result)->toList());
    }
}
