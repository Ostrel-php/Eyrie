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
use PHPUnit\Framework\Attributes\DataProvider;

/** Relations against PostgreSQL, with the same oracle as IntegrationTest: SQL and PHP must agree. */
final class RelationIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
    }

    public function testIncludeLoadsCollectionsWithOneMoreQuery(): void
    {
        $users = $this->database->from(User::class)->include(static fn (User $u) => $u->orders)->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame(
            [[120, 80], [300], [], [10, 20, 30], []],
            array_map(static fn (User $u) => array_column($u->orders, 'amount'), $users),
        );
    }

    public function testIncludeJoinsManyToOneRelations(): void
    {
        $orders = $this->database->from(Order::class)->include(static fn (Order $o) => $o->user->country)->orderBy(static fn (Order $o) => $o->id)->toList();

        self::assertSame(['GB', 'GB', 'GB', 'FI', 'FI', 'FI'], array_map(static fn (Order $o) => $o->user->country?->code, $orders));
        self::assertSame('Ada', $orders[0]->user->firstName);
    }

    public function testMissingRelationIsNull(): void
    {
        $ken = $this->database->from(User::class)->include(static fn (User $u) => $u->country)->where(static fn (User $u) => 'Ken' === $u->firstName)->first();

        self::assertInstanceOf(User::class, $ken);
        self::assertNull($ken->country);
    }

    public function testRelationsAreNotLoadedLazily(): void
    {
        $user = $this->database->from(User::class)->first();
        self::assertInstanceOf(User::class, $user);

        $this->expectException(\Error::class);
        $this->expectExceptionMessageMatches('/must not be accessed before initialization/');
        $user->orders; // @phpstan-ignore expr.resultUnused (reading the uninitialized property is the test)
    }

    public function testProjectionCountsACollection(): void
    {
        $rows = $this->database->from(User::class)
            ->orderBy(static fn (User $u) => $u->id)
            ->select(static fn (User $u) => ['name' => $u->firstName, 'orders' => \count($u->orders), 'country' => $u->country?->code])
            ->toList();

        self::assertSame([
            ['name' => 'Ada', 'orders' => 2, 'country' => 'GB'],
            ['name' => 'Alan', 'orders' => 1, 'country' => 'GB'],
            ['name' => 'Grace', 'orders' => 0, 'country' => 'US'],
            ['name' => 'Linus', 'orders' => 3, 'country' => 'FI'],
            ['name' => 'Ken', 'orders' => 0, 'country' => null],
        ], $rows);
    }

    /** @return iterable<string, array{\Closure(User): bool}> */
    public static function userPredicates(): iterable
    {
        $min = 100;
        yield 'array_any' => [static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount > $min)];
        yield 'array_all, true without orders' => [static fn (User $u) => array_all($u->orders, static fn (Order $o) => $o->amount < 100)];
        yield 'count' => [static fn (User $u) => \count($u->orders) >= 2];
        yield 'no orders' => [static fn (User $u) => 0 === \count($u->orders)];
        yield 'correlated' => [static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount > $u->age)];
        yield 'nullsafe navigation' => [static fn (User $u) => 'GB' === $u->country?->code];
        yield 'not equal through a nullable relation' => [static fn (User $u) => 'GB' !== $u->country?->code];
        yield 'two nullable columns, both null' => [static fn (User $u) => $u->nickname === $u->country?->code];
        yield 'two nullable columns, not equal' => [static fn (User $u) => $u->nickname !== $u->country?->code];
        yield 'two nullable columns, negated' => [static fn (User $u) => !($u->nickname === $u->country?->code)];
        yield 'nullable column on the right' => [static fn (User $u) => $u->firstName !== $u->nickname];
        yield 'not, through a nullable relation' => [static fn (User $u) => !('GB' === $u->country?->code)];
        yield 'array_all on a nullable column' => [static fn (User $u) => array_all($u->orders, static fn (Order $o) => !('ada' === $u->nickname))];
        yield 'null relation' => [static fn (User $u) => null === $u->country];
    }

    /** @param \Closure(User): bool $predicate */
    #[DataProvider('userPredicates')]
    public function testUserPredicatesMatchPhp(\Closure $predicate): void
    {
        $all = $this->database->from(User::class)->include(static fn (User $u) => [$u->orders, $u->country])->toList();
        $expected = array_column(array_values(array_filter($all, $predicate)), 'id');
        sort($expected);

        self::assertSame($expected, array_column($this->database->from(User::class)->where($predicate)->orderBy(static fn (User $u) => $u->id)->toList(), 'id'));
    }

    /** @return iterable<string, array{\Closure(Order): bool}> */
    public static function orderPredicates(): iterable
    {
        yield 'join' => [static fn (Order $o) => $o->user->age > 30];
        yield 'two joins' => [static fn (Order $o) => 'FI' === $o->user->country?->code];
        yield 'join and column' => [static fn (Order $o) => $o->amount > $o->user->age];
    }

    /** @param \Closure(Order): bool $predicate */
    #[DataProvider('orderPredicates')]
    public function testOrderPredicatesMatchPhp(\Closure $predicate): void
    {
        $all = $this->database->from(Order::class)->include(static fn (Order $o) => $o->user->country)->toList();
        $expected = array_column(array_values(array_filter($all, $predicate)), 'id');
        sort($expected);

        self::assertSame($expected, array_column($this->database->from(Order::class)->where($predicate)->orderBy(static fn (Order $o) => $o->id)->toList(), 'id'));
    }
}
