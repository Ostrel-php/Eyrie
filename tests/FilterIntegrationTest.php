<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Order;
use App\Tag;
use App\User;
use Eyrie\Database;
use Eyrie\Filter;
use Eyrie\Tests\Fixtures\Filters\CountriesExcept;
use Eyrie\Tests\Fixtures\Filters\LargeOrders;
use Eyrie\Tests\Fixtures\Filters\UsersOf;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function testSetBasedWritesThroughARelationAreFiltered(): void
    {
        $british = $this->database->filtered(new UsersOf('GB'));
        $this->database->pdo->beginTransaction();
        try {
            self::assertSame(3, $british->from(Order::class)->where(static fn (Order $o) => $o->user->age > 10)->update(static fn (Order $o) => ['amount' => 0]));
            self::assertSame([0, 0, 0, 10, 20, 30], $this->database->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->select(static fn (Order $o) => $o->amount)->toList());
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

    /** @return iterable<string, array{\Closure(Database): mixed, Filter, mixed, mixed}> */
    public static function reached(): iterable
    {
        $british = new UsersOf('GB');
        $large = new LargeOrders(100);
        $names = static fn (array $entities) => array_column($entities, 'name');
        yield 'condition through a relation' => [static fn (Database $db) => $db->from(Order::class)->where(static fn (Order $o) => $o->user->age > 10)->count(), $british, 6, 3];
        yield 'projection through a relation' => [static fn (Database $db) => $db->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->select(static fn (Order $o) => $o->user->firstName)->toList(), $british, ['Ada', 'Ada', 'Alan', 'Linus', 'Linus', 'Linus'], ['Ada', 'Ada', 'Alan']];
        yield 'sort through a relation' => [static fn (Database $db) => $db->from(Order::class)->orderBy(static fn (Order $o) => $o->user->age)->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList(), $british, [10, 20, 30, 80, 120, 300], [80, 120, 300]];
        yield 'sort by a path' => [static fn (Database $db) => $db->from(Order::class)->orderByPath('user.age', \SortDirection::Descending)->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList(), $british, [300, 80, 120, 10, 20, 30], [300, 80, 120]];
        yield 'condition on a path' => [static fn (Database $db) => $db->from(Order::class)->wherePath('user.age', '>', 10)->count(), $british, 6, 3];
        yield 'any() on a collection' => [static fn (Database $db) => array_column($db->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount < 200))->orderBy(static fn (User $u) => $u->id)->toList(), 'firstName'), $large, ['Ada', 'Linus'], ['Ada']];
        yield 'all() on a collection' => [static fn (Database $db) => $db->from(User::class)->where(static fn (User $u) => array_all($u->orders, static fn (Order $o) => $o->amount >= 100))->count(), $large, 3, 5];
        yield 'count() of a collection' => [static fn (Database $db) => $db->from(User::class)->orderBy(static fn (User $u) => $u->id)->select(static fn (User $u) => \count($u->orders))->toList(), $large, [2, 1, 0, 3, 0], [1, 1, 0, 0, 0]];
        yield 'filter reading a relation, in a subquery' => [static fn (Database $db) => $names($db->from(Tag::class)->where(static fn (Tag $t) => array_any($t->users, static fn (User $u) => $u->age > 30))->orderBy(static fn (Tag $t) => $t->id)->toList()), new UsersOf('US'), ['math', 'compiler'], ['compiler']];
        yield 'collection read from its link table' => [static fn (Database $db) => $names($db->from(Tag::class)->where(static fn (Tag $t) => array_any($t->users, static fn (User $u) => 3 === $u->id))->toList()), $british, ['compiler'], []];
        yield 'count() of a many-to-many collection' => [static fn (Database $db) => $db->from(Tag::class)->orderBy(static fn (Tag $t) => $t->id)->select(static fn (Tag $t) => \count($t->users))->toList(), $british, [2, 1, 2], [2, 0, 1]];
        yield 'aggregate through a relation' => [static fn (Database $db) => $db->from(Order::class)->sum(static fn (Order $o) => $o->user->age), $british, 164, 113];
        yield 'group by a relation' => [static fn (Database $db) => $db->from(Order::class)->groupBy(static fn (Order $o) => $o->user->firstName, static fn (string $name, array $orders) => ['name' => $name, 'count' => \count($orders)])->toList(), new UsersOf('FI'), [['name' => 'Ada', 'count' => 2], ['name' => 'Alan', 'count' => 1], ['name' => 'Linus', 'count' => 3]], [['name' => 'Linus', 'count' => 3]]];
        yield 'page sorted through a relation' => [static fn (Database $db) => array_column($db->from(Order::class)->orderBy(static fn (Order $o) => $o->user->age)->page(2, $db->from(Order::class)->orderBy(static fn (Order $o) => $o->user->age)->page(2)->next)->items, 'amount'), $british, [30, 120], [300]];
        yield 'relation that cannot be null, in a subquery' => [static fn (Database $db) => $db->from(Order::class)->where(static fn (Order $o) => $db->from(Order::class)->any(static fn (Order $x) => $x->amount === $o->amount + 10 && $x->user->age > 0))->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList(), $british, [10, 20], []];
        yield 'query on another entity' => [static fn (Database $db) => array_column($db->from(User::class)->where(static fn (User $u) => $db->from(Order::class)->any(static fn (Order $o) => $o->user->id === $u->id && $o->amount < 200))->orderBy(static fn (User $u) => $u->id)->toList(), 'firstName'), $large, ['Ada', 'Linus'], ['Ada']];
    }

    /** @param \Closure(Database): mixed $query */
    #[DataProvider('reached')]
    public function testFilteredEntitiesReachedThroughARelationAreFiltered(\Closure $query, Filter $filter, mixed $unfiltered, mixed $filtered): void
    {
        self::assertSame($unfiltered, $query($this->database));
        self::assertSame($filtered, $query($this->database->filtered($filter)));
    }

    public function testJoinsInsideASubqueryAreFiltered(): void
    {
        $query = static fn (Database $db) => array_column($db->from(Tag::class)->where(static fn (Tag $t) => array_any($t->users, static fn (User $u) => 'FI' === $u->country?->code))->toList(), 'name');

        self::assertSame(['kernel'], $query($this->database));
        self::assertSame([], $query($this->database->filtered(new CountriesExcept('FI'))));
    }

    public function testAHiddenEntityOfANullableRelationIsNull(): void
    {
        $users = $this->database->filtered(new CountriesExcept('FI'))->from(User::class)->include(static fn (User $u) => $u->country)->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame(['GB', 'GB', 'US', null, null], array_map(static fn (User $u) => $u->country?->code, $users));
    }

    public function testAHiddenEntityOfARelationThatCannotBeNullHidesTheRow(): void
    {
        $orders = $this->database->filtered(new UsersOf('GB'))->from(Order::class)->include(static fn (Order $o) => $o->user)->orderBy(static fn (Order $o) => $o->id)->toList();

        self::assertSame(['Ada', 'Ada', 'Alan'], array_map(static fn (Order $o) => $o->user->firstName, $orders));
    }

    public function testTheConditionOfAFilterIsNotFiltered(): void
    {
        // the filter of User reads the country, whose filter would hide FI
        $finnish = $this->database->filtered(new UsersOf('FI'), new CountriesExcept('FI'));

        self::assertSame(['Linus'], array_column($finnish->from(User::class)->toList(), 'firstName'));
        self::assertSame([10, 20, 30], $finnish->from(Order::class)->where(static fn (Order $o) => '' !== $o->user->firstName)->orderBy(static fn (Order $o) => $o->amount)->select(static fn (Order $o) => $o->amount)->toList());
    }

    public function testTheSqlOfADatabaseWithoutFiltersIsUnchanged(): void
    {
        [$sql] = $this->database->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->user->age > 10))->toSql();

        self::assertStringNotContainsString('EXISTS (SELECT 1 FROM "users"', $sql);
        self::assertSame(1, substr_count($sql, 'EXISTS'));
    }

    public function testAFilterOnAnotherEntityDoesNotPreventTheJoin(): void
    {
        $orders = $this->database->filtered(new LargeOrders(100))->from(Order::class)->include(static fn (Order $o) => $o->user)->orderBy(static fn (Order $o) => $o->user->firstName)->toList();

        self::assertSame([[120, 'Ada'], [300, 'Alan']], array_map(static fn (Order $o) => [$o->amount, $o->user->firstName], $orders));
    }

    public function testTheConditionIsInTheSql(): void
    {
        [$sql, $params] = $this->database->filtered(new UsersOf('FI'))->from(User::class)->toSql();

        self::assertStringContainsString('WHERE', $sql);
        self::assertContains('FI', $params);
    }
}
