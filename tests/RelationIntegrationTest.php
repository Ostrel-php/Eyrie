<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Order;
use App\Profile;
use App\Tag;
use App\User;
use Eyrie\Database;
use Eyrie\Tests\Fixtures\StatementLog;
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

    public function testIncludeLoadsOneToOneRelationsFromBothSides(): void
    {
        $users = $this->database->from(User::class)->include(static fn (User $u) => $u->profile)->orderBy(static fn (User $u) => $u->id)->toList();
        self::assertSame(['First programmer', null, 'Compiler pioneer', null, null], array_map(static fn (User $u) => $u->profile?->bio, $users));

        $profile = $this->database->from(Profile::class)->include(static fn (Profile $p) => $p->user)->orderBy(static fn (Profile $p) => $p->id)->first();
        self::assertSame('Ada', $profile?->user->firstName);
    }

    public function testIncludeLoadsManyToManyRelationsFromBothSides(): void
    {
        $users = $this->database->from(User::class)->include(static fn (User $u) => $u->tags)->orderBy(static fn (User $u) => $u->id)->toList();
        self::assertSame([['math'], ['math', 'compiler'], ['compiler'], ['kernel'], []], array_map(static fn (User $u) => array_column($u->tags, 'name'), $users));

        $tags = $this->database->from(Tag::class)->include(static fn (Tag $t) => $t->users)->orderBy(static fn (Tag $t) => $t->id)->toList();
        self::assertSame([['Ada', 'Alan'], ['Linus'], ['Alan', 'Grace']], array_map(static fn (Tag $t) => array_column($t->users, 'firstName'), $tags));
    }

    public function testIncludeGoesThroughCollections(): void
    {
        $log = new StatementLog();
        $database = new Database(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')), self::cacheDir(), logger: $log);
        $tags = $database->from(Tag::class)
            ->include(static fn (Tag $t) => $t->users, static fn (User $u) => $u->orders, static fn (Order $o) => $o->user->country)
            ->include(static fn (Tag $t) => $t->users, static fn (User $u) => $u->profile)
            ->orderBy(static fn (Tag $t) => $t->id)
            ->toList();

        self::assertCount(3, $log->statements, 'one query per collection, whatever the number of entities');
        $read = static fn (User $u) => [$u->firstName, $u->profile?->bio, array_map(static fn (Order $o) => [$o->amount, $o->user->country?->code], $u->orders)];
        self::assertSame([
            [['Ada', 'First programmer', [[120, 'GB'], [80, 'GB']]], ['Alan', null, [[300, 'GB']]]],
            [['Linus', null, [[10, 'FI'], [20, 'FI'], [30, 'FI']]]],
            [['Alan', null, [[300, 'GB']]], ['Grace', 'Compiler pioneer', []]],
        ], array_map(static fn (Tag $t) => array_map($read, $t->users), $tags));
    }

    public function testIncludeContinuesAfterAJoinedRelation(): void
    {
        $orders = $this->database->from(Order::class)
            ->include(static fn (Order $o) => $o->user, static fn (User $u) => [$u->tags, $u->country])
            ->orderBy(static fn (Order $o) => $o->id)
            ->take(3)
            ->toList();

        self::assertSame([['GB', ['math']], ['GB', ['math']], ['GB', ['math', 'compiler']]], array_map(static fn (Order $o) => [$o->user->country?->code, array_column($o->user->tags, 'name')], $orders));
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
        yield 'one-to-one' => [static fn (User $u) => 'First programmer' === $u->profile?->bio];
        yield 'no one-to-one' => [static fn (User $u) => null === $u->profile];
        yield 'not equal through a one-to-one' => [static fn (User $u) => 'First programmer' !== $u->profile?->bio];
        yield 'many-to-many, any' => [static fn (User $u) => array_any($u->tags, static fn (Tag $t) => 'math' === $t->name)];
        yield 'many-to-many, all' => [static fn (User $u) => array_all($u->tags, static fn (Tag $t) => 'math' === $t->name)];
        yield 'many-to-many, count' => [static fn (User $u) => 2 === \count($u->tags)];
        yield 'many-to-many, by key' => [static fn (User $u) => array_any($u->tags, static fn (Tag $t) => 3 === $t->id)];
        yield 'many-to-many, nested' => [static fn (User $u) => array_any($u->tags, static fn (Tag $t) => \count($t->users) > 1 && array_any($t->users, static fn (User $other) => $other->id > $u->id))];
        yield 'null relation' => [static fn (User $u) => null === $u->country];
    }

    /** @param \Closure(User): bool $predicate */
    #[DataProvider('userPredicates')]
    public function testUserPredicatesMatchPhp(\Closure $predicate): void
    {
        $all = $this->database->from(User::class)
            ->include(static fn (User $u) => [$u->orders, $u->country, $u->profile])
            ->include(static fn (User $u) => $u->tags, static fn (Tag $t) => $t->users)
            ->toList();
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
