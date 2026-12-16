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
use Eyrie\Exception\UntranslatableExpression;

final class RelationTranslationTest extends TestCase
{
    private const string ORDERS = 'SELECT t0."id", t0."amount", t0."placed_at" FROM "orders" t0';
    private const string USERS = 'SELECT t0."id", t0."email", t0."first_name", t0."last_name", t0."age", t0."status", t0."nickname", t0."created_at" FROM "users" t0';
    private const string JOIN_USER = 'LEFT JOIN "users" "t0.user" ON "t0.user"."id" = t0."user_id"';
    private const string JOIN_COUNTRY = 'LEFT JOIN "countries" "t0.user.country" ON "t0.user.country"."id" = "t0.user"."country_id"';

    public function testManyToOneNavigationJoins(): void
    {
        self::assertSame(
            [self::ORDERS.' '.self::JOIN_USER.' '.self::JOIN_COUNTRY.' WHERE ("t0.user.country"."code" = ?)', ['GB']],
            self::db()->from(Order::class)->where(static fn (Order $o) => 'GB' === $o->user->country?->code)->toSql(),
        );
    }

    public function testClosuresShareTheirJoins(): void
    {
        self::assertSame(
            [self::ORDERS.' '.self::JOIN_USER.' WHERE ("t0.user"."age" > 30) ORDER BY "t0.user"."email" ASC', []],
            self::db()->from(Order::class)
                ->where(static fn (Order $o) => $o->user->age > 30)
                ->orderBy(static fn (Order $o) => $o->user->email)
                ->toSql(),
        );
    }

    public function testThePrimaryKeyOfARelationIsTheForeignKey(): void
    {
        self::assertSame(
            [self::ORDERS.' WHERE (t0."user_id" = ?) ORDER BY t0."user_id" ASC', [1]],
            self::db()->from(Order::class)
                ->where(static fn (Order $o) => $o->user->id === (int) '1')
                ->orderBy(static fn (Order $o) => $o->user->id)
                ->toSql(),
        );
        self::assertSame(
            self::ORDERS.' '.self::JOIN_USER.' WHERE (1 IS DISTINCT FROM "t0.user"."country_id")',
            self::db()->from(Order::class)->where(static fn (Order $o) => 1 !== $o->user->country?->id)->toSql()[0],
            'a nullable foreign key is compared as null',
        );
    }

    public function testNullRelationComparesTheForeignKey(): void
    {
        self::assertSame(
            [self::USERS.' WHERE (t0."country_id" IS NULL)', []],
            self::db()->from(User::class)->where(static fn (User $u) => null === $u->country)->toSql(),
        );
    }

    public function testArrayAnyIsAnExistsSubquery(): void
    {
        $min = 100;
        self::assertSame(
            [self::USERS.' WHERE EXISTS (SELECT 1 FROM "orders" s1 WHERE s1."user_id" = t0."id" AND (s1."amount" > ?))', [100]],
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount > $min))->toSql(),
        );
    }

    public function testArrayAllKeepsPhpSemanticsForUnknownValues(): void
    {
        self::assertSame(
            [self::USERS.' WHERE NOT EXISTS (SELECT 1 FROM "orders" s1 WHERE s1."user_id" = t0."id" AND ((s1."amount" < 100)) IS NOT TRUE)', []],
            self::db()->from(User::class)->where(static fn (User $u) => array_all($u->orders, static fn (Order $o) => $o->amount < 100))->toSql(),
        );
    }

    public function testCountIsASubquery(): void
    {
        self::assertSame(
            [self::USERS.' WHERE ((SELECT COUNT(*) FROM "orders" s1 WHERE s1."user_id" = t0."id") >= 2)', []],
            self::db()->from(User::class)->where(static fn (User $u) => \count($u->orders) >= 2)->toSql(),
        );
        self::assertSame(
            'SELECT t0."email", (SELECT COUNT(*) FROM "orders" s1 WHERE s1."user_id" = t0."id") FROM "users" t0',
            self::db()->from(User::class)->select(static fn (User $u) => ['email' => $u->email, 'orders' => \count($u->orders)])->toSql()[0],
        );
    }

    public function testNestedClosureReadsTheOuterParameter(): void
    {
        self::assertSame(
            self::USERS.' WHERE EXISTS (SELECT 1 FROM "orders" s1 WHERE s1."user_id" = t0."id" AND (s1."amount" > t0."age"))',
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount > $u->age))->toSql()[0],
        );
    }

    public function testSubqueryHasItsOwnJoins(): void
    {
        self::assertSame(
            self::USERS.' WHERE EXISTS (SELECT 1 FROM "orders" s1 LEFT JOIN "users" "s1.user" ON "s1.user"."id" = s1."user_id" WHERE s1."user_id" = t0."id" AND ("s1.user"."age" > 18))',
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->user->age > 18))->toSql()[0],
        );
    }

    public function testIncludeJoinsAndSelectsTheRelations(): void
    {
        self::assertSame(
            'SELECT t0."id", t0."amount", t0."placed_at", "t0.user"."id", "t0.user"."email", "t0.user"."first_name", "t0.user"."last_name", "t0.user"."age", "t0.user"."status", "t0.user"."nickname", "t0.user"."created_at", "t0.user.country"."id", "t0.user.country"."code", "t0.user.country"."name" FROM "orders" t0 '.self::JOIN_USER.' '.self::JOIN_COUNTRY,
            self::db()->from(Order::class)->include(static fn (Order $o) => $o->user->country)->toSql()[0],
        );
    }

    public function testOneToOneIsJoinedByTheKeyOfTheOtherSide(): void
    {
        $join = ' LEFT JOIN "profiles" "t0.profile" ON "t0.profile"."user_id" = t0."id"';
        self::assertSame(
            [self::USERS.$join.' WHERE ("t0.profile"."bio" = ?)', ['x']],
            self::db()->from(User::class)->where(static fn (User $u) => 'x' === $u->profile?->bio)->toSql(),
        );
        self::assertSame(
            [self::USERS.$join.' WHERE ("t0.profile"."id" IS NULL)', []],
            self::db()->from(User::class)->where(static fn (User $u) => null === $u->profile)->toSql(),
        );
    }

    public function testManyToManyGoesThroughTheLinkTable(): void
    {
        self::assertSame(
            [self::USERS.' WHERE EXISTS (SELECT 1 FROM "tags" s1 INNER JOIN "user_tags" s1_link ON s1_link."tag_id" = s1."id" WHERE s1_link."user_id" = t0."id" AND (s1."name" = ?))', ['math']],
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->tags, static fn (Tag $t) => 'math' === $t->name))->toSql(),
        );
    }

    public function testTheTargetOfALinkTableIsOnlyJoinedWhenItIsRead(): void
    {
        $id = 2;
        self::assertSame(
            self::USERS.' WHERE ((SELECT COUNT(*) FROM "user_tags" s1_link WHERE s1_link."user_id" = t0."id") > 1)',
            self::db()->from(User::class)->where(static fn (User $u) => \count($u->tags) > 1)->toSql()[0],
        );
        self::assertSame(
            [self::USERS.' WHERE EXISTS (SELECT 1 FROM "user_tags" s1_link WHERE s1_link."user_id" = t0."id" AND (s1_link."tag_id" = ?))', [2]],
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->tags, static fn (Tag $t) => $t->id === $id))->toSql(),
        );
        self::assertSame(
            self::USERS.' WHERE EXISTS (SELECT 1 FROM "tags" s1 INNER JOIN "user_tags" s1_link ON s1_link."tag_id" = s1."id" WHERE s1_link."user_id" = t0."id" AND ((s1_link."tag_id" > 1) AND (s1."name" = ?)))',
            self::db()->from(User::class)->where(static fn (User $u) => array_any($u->tags, static fn (Tag $t) => $t->id > 1 && 'math' === $t->name))->toSql()[0],
        );
    }

    public function testIncludeThroughACollectionNeedsASecondClosure(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('App\User::$orders is a collection: continue from its entities with a second closure, include(fn(...) => ...->orders, fn(...) => ...)');
        // @phpstan-ignore property.nonObject (the closure is never called: only its translation is checked)
        self::db()->from(User::class)->include(static fn (User $u) => $u->orders->user)->toSql();
    }

    public function testIncludeContinuesFromASinglePath(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('include() can only continue from a single path: call it once for each path');
        self::db()->from(User::class)->include(static fn (User $u) => [$u->orders, $u->tags], static fn (Tag $t) => $t->users)->toSql();
    }

    public function testVersionIsAColumnOfTheEntity(): void
    {
        self::assertSame('SELECT t0."id", t0."version", t0."bio" FROM "profiles" t0', self::db()->from(Profile::class)->toSql()[0]);
    }

    public function testGroupByTranslatesNativeAggregates(): void
    {
        self::assertSame(
            'SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX((t0."amount" * 2)) FROM "orders" t0 '.self::JOIN_USER.' '.self::JOIN_COUNTRY.' GROUP BY 1 ORDER BY 1 ASC',
            self::db()->from(Order::class)->groupBy(
                static fn (Order $o) => $o->user->country?->code,
                static fn (?string $country, array $orders) => [$country, \count($orders), array_sum(array_column($orders, 'amount')), max(array_map(static fn (Order $o) => $o->amount * 2, $orders))],
            )->toSql()[0],
        );
    }

    public function testDivisionKeepsPhpSemantics(): void
    {
        self::assertSame(
            self::USERS.' WHERE ((CAST(t0."age" AS DOUBLE PRECISION) / 2) > 20.25)',
            self::db()->from(User::class)->where(static fn (User $u) => $u->age / 2 > 20.25)->toSql()[0],
        );
    }

    public function testCollectionCannotBeComparedDirectly(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/is a collection: use array_any\(\), array_all\(\) or count\(\)/');
        self::db()->from(User::class)->where(static fn (User $u) => [] === $u->orders)->toSql();
    }

    public function testIncludeExpectsARelationPath(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/include\(\) expects a path of relations/');
        self::db()->from(Order::class)->include(static fn (Order $o) => $o->amount + 1)->toSql();
    }
}
