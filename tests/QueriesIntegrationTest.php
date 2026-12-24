<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Country;
use App\Order;
use App\Tag;
use App\User;
use App\UserStatus;
use Eyrie\Database;
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LockNotAvailableException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Query;
use Eyrie\Tests\Fixtures\StatementLog;
use PHPUnit\Framework\Attributes\DataProvider;

/** Reading by batches, locks, distinct results, filtered collections and subqueries. */
final class QueriesIntegrationTest extends TestCase
{
    private Database $database;
    private StatementLog $log;

    protected function setUp(): void
    {
        $this->log = new StatementLog();
        $this->database = self::database($this->log);
    }

    public function testResultsAreReadByBatches(): void
    {
        $this->database->transaction(function (Database $db): void {
            self::isMysql() && $db->pdo->exec(self::isMariadb() ? 'SET SESSION max_recursive_iterations = 10000' : 'SET SESSION cte_max_recursion_depth = 10000');
            $db->pdo->exec('CREATE '.(self::isMysql() ? 'TEMPORARY' : 'TEMP').' TABLE countries '.(self::isPostgres() ? 'ON COMMIT DROP ' : '').'AS WITH RECURSIVE s (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM s WHERE i < 2500) SELECT i AS id, CAST(i AS '.(self::isMysql() ? 'CHAR' : 'TEXT').") AS code, 'c' || i AS name FROM s");
            $max = 2400;
            $query = $db->from(Country::class)->where(static fn (Country $c) => $c->id <= $max)->orderBy(static fn (Country $c) => $c->id);
            $ids = [];
            foreach ($query as $i => $country) {
                self::assertInstanceOf(Country::class, $country);
                $ids[$i] = $country->id;
            }
            self::assertSame(range(1, 2400), $ids);
            self::assertCount(self::isPostgres() ? 4 : 0, array_filter($this->log->statements, static fn (string $sql) => str_contains($sql, 'eyrie_cursor_1')), 'one DECLARE, three FETCH');
            self::assertSame(['c1', 'c2'], iterator_to_array($query->take(2)->select(static fn (Country $c) => $c->name)));
        });
    }

    public function testAnInterruptedLoopClosesItsCursor(): void
    {
        $query = $this->database->from(User::class)->include(static fn (User $u) => $u->orders)->orderBy(static fn (User $u) => $u->id);
        self::assertEquals($query->toList(), iterator_to_array($query), 'outside of a transaction, with a collection');

        foreach ($query as $user) {
            self::assertSame(1, $user->id);
            break;
        }
        self::isPostgres() && self::assertSame([[0]], $this->database->fetchAll('SELECT COUNT(*) FROM pg_cursors WHERE name LIKE \'eyrie%\'', []));
    }

    public function testLockedRowsAreSkipped(): void
    {
        self::isSqlite() && self::markTestSkipped('SQLite locks the whole database');
        $other = self::database();
        $jobs = static fn (Database $db): Query => $db->from(User::class)->include(static fn (User $u) => $u->country)->orderBy(static fn (User $u) => $u->id)->take(2);
        $this->database->transaction(static function (Database $db) use ($jobs, $other): void {
            self::assertSame([1, 2], array_column($jobs($db)->forUpdate()->toList(), 'id'));
            self::assertSame([3, 4], $other->transaction(static fn (Database $o) => array_column($jobs($o)->forUpdate(skipLocked: true)->toList(), 'id')));
            self::assertSame([1, 2], array_column($jobs($other)->toList(), 'id'), 'reading is not blocked');
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('forUpdate() needs a transaction');
        $jobs($this->database)->forUpdate()->first();
    }

    public function testRawSqlConvertsItsParametersAsTheQueriesDo(): void
    {
        $active = $this->database->from(User::class)->where(static fn (User $u) => UserStatus::Active === $u->status)->count();
        self::assertSame($active, (int) $this->database->fetchAll('SELECT COUNT(*) FROM users WHERE status = ?', [UserStatus::Active])[0][0]);
        $before = new \DateTimeImmutable('2100-01-01');
        self::assertSame(5, (int) $this->database->fetchAll('SELECT COUNT(*) FROM users WHERE created_at < ?', [$before])[0][0]);
        self::assertSame(0, $this->database->execute('UPDATE users SET status = ? WHERE created_at > ?', [UserStatus::Disabled, $before]));

        $this->expectException(InvalidArgumentException::class);
        $this->database->fetchAll('SELECT ?', [[1, 2]]);
    }

    public function testEveryErrorOfEyrieIsAnEyrieException(): void
    {
        try {
            $this->database->from(User::class)->wherePath('age', 'between', 18); // @phpstan-ignore argument.type (as sent by a client)
            self::fail('unknown operator');
        } catch (EyrieException $e) {
            self::assertInstanceOf(\InvalidArgumentException::class, $e);
            self::assertSame("wherePath() takes =, <>, <, <=, >, >=, in, startsWith, endsWith or contains: 'between' given", $e->getMessage());
        }
        try {
            $this->database->from(User::class)->forUpdate()->first();
            self::fail('a lock needs a transaction');
        } catch (EyrieException $e) {
            self::assertInstanceOf(\LogicException::class, $e);
        }
    }

    public function testSharedLocksAndNoWait(): void
    {
        self::isSqlite() && self::markTestSkipped('SQLite locks the whole database');
        $other = self::database();
        $jobs = static fn (Database $db): Query => $db->from(User::class)->include(static fn (User $u) => $u->country)->orderBy(static fn (User $u) => $u->id)->take(2);
        $this->database->transaction(static function (Database $db) use ($jobs, $other): void {
            self::assertSame([1, 2], array_column($jobs($db)->forShare()->toList(), 'id'));
            $other->transaction(static function (Database $o) use ($jobs): void {
                self::assertSame([1, 2], array_column($jobs($o)->forShare(noWait: true)->toList(), 'id'), 'the lock is shared');
                try {
                    $o->transaction(static fn (Database $n) => $jobs($n)->forUpdate(noWait: true)->toList());
                    self::fail('the rows are share-locked');
                } catch (LockNotAvailableException $e) {
                    self::assertInstanceOf(\PDOException::class, $e);
                }
                self::assertGreaterThanOrEqual(4, $o->from(User::class)->count(), 'the outer transaction goes on');
            });
        });
        $this->database->transaction(static function (Database $db) use ($jobs, $other): void {
            self::assertSame([1, 2], array_column($jobs($db)->forUpdate()->toList(), 'id'));
            self::assertSame([3, 4], $other->transaction(static fn (Database $o) => array_column($jobs($o)->forShare(skipLocked: true)->toList(), 'id')));
        });

        try {
            $jobs($this->database)->forShare(skipLocked: true, noWait: true);
            self::fail('skipLocked and noWait contradict each other');
        } catch (\LogicException $e) {
            self::assertSame('forShare() takes skipLocked or noWait, not both', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('forShare() needs a transaction');
        $jobs($this->database)->forShare()->first();
    }

    public function testDistinctResults(): void
    {
        $codes = $this->database->from(User::class)->where(static fn (User $u) => null !== $u->country)->select(static fn (User $u) => $u->country?->code)->orderBy(static fn (User $u) => $u->country?->code);

        self::assertSame(['FI', 'GB', 'GB', 'US'], $codes->toList());
        self::assertSame(['FI', 'GB', 'US'], $codes->distinct()->toList());
        self::assertSame(3, $codes->distinct()->count());
        self::assertSame(2, $codes->distinct()->take(2)->count());

        $this->expectException(\LogicException::class);
        $codes->distinct()->groupBy(static fn (User $u) => $u->age, static fn (int $age) => $age);
    }

    /** @return iterable<string, array{\Closure(User): mixed, \Closure(Order): bool}> */
    public static function filters(): iterable
    {
        $min = 100;
        yield 'captured value' => [static fn (User $u) => array_filter($u->orders, static fn (Order $o) => $o->amount >= $min), static fn (Order $o) => $o->amount >= $min];
        yield 'computed value' => [static fn (User $u) => array_filter($u->orders, static fn (Order $o) => $o->placedAt > new \DateTimeImmutable('2026-02-15')), static fn (Order $o) => $o->placedAt > new \DateTimeImmutable('2026-02-15')];
        yield 'relation' => [static fn (User $u) => array_filter($u->orders, static fn (Order $o) => 1 === $o->user->id && $o->amount > $min), static fn (Order $o) => 1 === $o->user->id && $o->amount > $min];
    }

    /**
     * @param \Closure(User): mixed $include
     * @param \Closure(Order): bool $filter
     */
    #[DataProvider('filters')]
    public function testAnIncludedCollectionIsFiltered(\Closure $include, \Closure $filter): void
    {
        $users = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id);
        $expected = $users->include(static fn (User $u) => $u->orders, static fn (Order $o) => $o->user)->toList();
        foreach ($expected as $user) {
            $user->orders = array_values(array_filter($user->orders, $filter));
        }

        self::assertEquals($expected, $users->include($include, static fn (Order $o) => $o->user)->toList());
    }

    public function testSeveralCollectionsAreFiltered(): void
    {
        $name = 'm';
        $users = $this->database->from(User::class)
            ->include(static fn (User $u) => [array_filter($u->orders, static fn (Order $o) => $o->amount > 100), array_filter($u->tags, static fn (Tag $t) => str_starts_with($t->name, $name)), $u->country])
            ->orderBy(static fn (User $u) => $u->id)
            ->toList();
        $all = $this->database->from(User::class)->include(static fn (User $u) => [$u->orders, $u->tags])->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame(array_map(static fn (User $u) => \count(array_filter($u->orders, static fn (Order $o) => $o->amount > 100)), $all), array_map(static fn (User $u) => \count($u->orders), $users));
        self::assertSame(array_map(static fn (User $u) => \count(array_filter($u->tags, static fn (Tag $t) => str_starts_with($t->name, $name))), $all), array_map(static fn (User $u) => \count($u->tags), $users));
        self::assertNotNull($users[0]->country);
    }

    /** @return iterable<string, array{\Closure(User): mixed, string}> */
    public static function invalidFilters(): iterable
    {
        yield 'owner' => [static fn (User $u) => array_filter($u->orders, static fn (Order $o) => $o->amount > $u->age), 'can only use its own entities'];
        yield 'single entity' => [static fn (User $u) => array_filter($u->country, static fn (Country $c) => 'FR' === $c->code), 'country is a single entity']; // @phpstan-ignore argument.type, argument.type (the mistake that is refused)
        yield 'mode' => [static fn (User $u) => array_filter($u->orders, static fn (Order $o, int $i) => $i > 0, \ARRAY_FILTER_USE_BOTH), 'Expected array_filter($entity->collection, fn(...) => ...)'];
    }

    /** @param \Closure(User): mixed $include */
    #[DataProvider('invalidFilters')]
    public function testInvalidFiltersAreRefused(\Closure $include, string $message): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage($message);
        $this->database->from(User::class)->include($include)->toList();
    }

    /** @return iterable<string, array{\Closure(User): bool}> */
    public static function subqueries(): iterable
    {
        $db = false === getenv('DB_DSN') ? self::db() : self::database();
        $min = 100;
        yield 'any' => [static fn (User $u) => $db->from(Order::class)->any(static fn (Order $o) => $o->user->id === $u->id && $o->amount > $min)];
        yield 'not any' => [static fn (User $u) => !$db->from(Order::class)->where(static fn (Order $o) => $o->user->id === $u->id)->any()];
        yield 'count' => [static fn (User $u) => $db->from(User::class)->where(static fn (User $x) => $x->age < $u->age)->where(static fn (User $x) => $x->country?->code === $u->country?->code)->count() >= 1];
        yield 'sum' => [static fn (User $u) => $db->from(Order::class)->where(static fn (Order $o) => $o->user->email === $u->email)->sum(static fn (Order $o) => $o->amount) > 200];
        yield 'maximum of a nullable column' => [static fn (User $u) => $u->age === $db->from(User::class)->where(static fn (User $x) => $x->status === $u->status)->max(static fn (User $x) => $x->age)];
        yield 'nested in a collection' => [static fn (User $u) => array_any($u->orders, static fn (Order $o) => $o->amount === $db->from(Order::class)->where(static fn (Order $x) => $x->user->id === $o->user->id)->min(static fn (Order $x) => $x->amount))];
        yield 'list of another query' => [static fn (User $u) => \in_array($u->id, $db->from(Order::class)->where(static fn (Order $o) => $o->amount > $min)->select(static fn (Order $o) => $o->user->id)->toList(), true)];
        yield 'not in a list with null' => [static fn (User $u) => !\in_array($u->firstName, $db->from(User::class)->select(static fn (User $x) => $x->nickname)->toList(), true)];
        yield 'nullable value in a list with null' => [static fn (User $u) => \in_array($u->nickname, $db->from(User::class)->where(static fn (User $x) => 1 !== $x->id)->select(static fn (User $x) => $x->nickname)->toList(), true)];
        yield 'nullable value not in a list' => [static fn (User $u) => !\in_array($u->nickname, $db->from(User::class)->where(static fn (User $x) => null !== $x->nickname)->orderBy(static fn (User $x) => $x->id)->take(1)->select(static fn (User $x) => $x->nickname)->toList(), true)];
    }

    /** @param \Closure(User): bool $condition */
    #[DataProvider('subqueries')]
    public function testSubqueriesGiveTheResultOfPhp(\Closure $condition): void
    {
        $users = self::database()->from(User::class)->include(static fn (User $u) => [$u->country, $u->orders])->orderBy(static fn (User $u) => $u->id);
        $loaded = $users->toList();
        foreach ($loaded as $user) {
            foreach ($user->orders as $order) {
                $order->user = $user;
            }
        }
        $expected = array_column(array_filter($loaded, $condition), 'id');
        self::assertNotSame([], $expected, 'the condition tells something');

        // the closure holds another connection to the same database
        $database = new \ReflectionFunction($condition)->getClosureUsedVariables()['db'];
        self::assertInstanceOf(Database::class, $database);
        self::assertSame($expected, array_column($database->from(User::class)->where($condition)->orderBy(static fn (User $u) => $u->id)->toList(), 'id'));
    }

    public function testTheListOfAnotherQueryIsASubquery(): void
    {
        $big = $this->database->from(Order::class)->where(static fn (Order $o) => $o->amount > 100);
        $users = $this->database->from(User::class);

        $subquery = self::isSqlite() || self::isMariadb()
            ? '(WITH q (v) AS (SELECT t0."user_id" FROM "orders" t0 WHERE (t0."amount" > 100)) SELECT * FROM q) AS q'
            : '(SELECT t0."user_id" FROM "orders" t0 WHERE (t0."amount" > 100)) AS q (v)';
        self::assertStringContainsString("(t0.\"id\" IN (SELECT v FROM $subquery WHERE v IS NOT NULL))", $users->where(static fn (User $u) => \in_array($u->id, $big->select(static fn (Order $o) => $o->user->id)->toList(), true))->toSql()[0]);

        $adults = $users->where(static fn (User $u) => $u->age > 40);
        $orders = $this->database->from(Order::class)->where(static fn (Order $o) => \in_array($o->user, $adults->toList(), true));
        self::assertStringContainsString('SELECT t0."id" FROM "users"', $orders->toSql()[0], 'entities are compared by primary key');
        self::assertSame(1, $orders->count());

        $elsewhere = self::database()->from(Order::class)->where(static fn (Order $o) => $o->amount > 100);
        self::assertStringContainsString(self::isSqlite() ? 'json_each(?)' : (self::isMysql() ? 'JSON_TABLE(?' : '= ANY(?)'), $users->where(static fn (User $u) => \in_array($u->id, $elsewhere->select(static fn (Order $o) => $o->user->id)->toList(), true))->toSql()[0], 'another connection: its list is sent');
    }

    public function testACorrelatedQueryReadsTheSameDatabase(): void
    {
        $other = self::database();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must read the same database');
        $this->database->from(User::class)->where(static fn (User $u) => $other->from(Order::class)->any(static fn (Order $o) => $o->user->id === $u->id))->count();
    }

    public function testOnlyWhereIsCorrelated(): void
    {
        $db = $this->database;
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage('Only where() can be called on a query that depends on the entity');
        $db->from(User::class)->where(static fn (User $u) => $db->from(Order::class)->where(static fn (Order $o) => $o->user->id === $u->id)->take(1)->count() > 0)->count();
    }
}
