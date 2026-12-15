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
use App\Profile;
use App\Tag;
use App\User;
use App\UserStatus;
use Eyrie\Database;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Tests\Fixtures\Category;
use Eyrie\Tests\Fixtures\StatementLog;

/** Writes against PostgreSQL. Each test runs in a transaction rolled back afterwards. */
final class WriteIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
        $this->database->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->rollBack();
        }
    }

    public function testInsertAssignsThePrimaryKey(): void
    {
        $france = new Country('FR', 'France');
        $this->database->insert($france);

        self::assertGreaterThan(3, $france->id);
        self::assertSame('France', $this->countryNamed('FR')?->name);
    }

    public function testInsertWritesManyToOneRelationsAsForeignKeys(): void
    {
        $grace = $this->user('Grace');
        $this->database->insert(new Order($grace, 42, new \DateTimeImmutable('2026-12-14 12:00:00+00')));

        $amounts = $this->database->from(Order::class)->where(static fn (Order $o) => 'Grace' === $o->user->firstName)->select(static fn (Order $o) => $o->amount)->toList();
        self::assertSame([42], $amounts);
    }

    public function testRelatedEntityMustBeInsertedFirst(): void
    {
        $user = $this->user('Ken');
        $user->country = new Country('JP', 'Japan');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('App\Country has no primary key value: insert it first');
        $this->database->update($user);
    }

    public function testUpdateAndDelete(): void
    {
        $ada = $this->user('Ada');
        $ada->email = 'ada@example.com';
        $ada->status = UserStatus::Disabled;
        $this->database->update($ada);

        $reloaded = $this->user('Ada');
        self::assertSame('ada@example.com', $reloaded->email);
        self::assertSame(UserStatus::Disabled, $reloaded->status);

        $this->database->delete($this->user('Ken'));
        self::assertCount(4, $this->database->from(User::class)->toList());
    }

    public function testTrackerWritesOnlyChangedColumns(): void
    {
        $alan = $this->user('Alan');
        $changes = $this->database->track($alan);
        self::assertSame(0, $changes->save());

        $alan->nickname = 'prof';
        $alan->age = 42;
        self::assertSame(1, $changes->save());
        self::assertSame(0, $changes->save(), 'a saved entity has a new snapshot');

        $reloaded = $this->user('Alan');
        self::assertSame(['prof', 42], [$reloaded->nickname, $reloaded->age]);
    }

    public function testTransactionRollsBackWhenTheClosureThrows(): void
    {
        try {
            $this->database->transaction(static function (Database $db): void {
                $db->insert(new Country('IT', 'Italy'));
                throw new \RuntimeException('cancel');
            });
        } catch (\RuntimeException) {
        }
        self::assertNull($this->countryNamed('IT'));

        $id = $this->database->transaction(static function (Database $db): int {
            $spain = new Country('ES', 'Spain');
            $db->insert($spain);

            return $spain->id;
        });
        self::assertSame($id, $this->countryNamed('ES')?->id);
    }

    public function testSetBasedDelete(): void
    {
        $max = 50;
        self::assertSame(3, $this->database->from(Order::class)->where(static fn (Order $o) => $o->amount < $max)->delete());
        self::assertSame(1, $this->database->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->take(1)->delete());
        self::assertSame([80, 300], $this->amounts());
    }

    public function testSetBasedUpdate(): void
    {
        $updated = $this->database->from(User::class)
            ->where(static fn (User $u) => UserStatus::Active === $u->status)
            ->update(static fn (User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);

        self::assertSame(3, $updated);
        self::assertSame(
            [[37, UserStatus::Pending], [42, UserStatus::Pending], [85, UserStatus::Disabled], [17, UserStatus::Pending], [26, UserStatus::Pending]],
            $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id)->select(static fn (User $u) => [$u->age, $u->status])->toList(),
        );
    }

    public function testSetBasedUpdateFilteredThroughARelation(): void
    {
        $updated = $this->database->from(Order::class)
            ->where(static fn (Order $o) => 'GB' === $o->user->country?->code)
            ->update(static fn (Order $o) => ['amount' => $o->amount * 2]);

        self::assertSame(3, $updated);
        self::assertSame([240, 160, 600, 10, 20, 30], $this->amounts());
    }

    public function testInsertBatchesTheEntitiesOfAClass(): void
    {
        $log = $this->log();
        $countries = array_map(static fn (int $i) => new Country("C$i", "Country $i"), range(1, 1000));
        $this->database->insert(...$countries);

        self::assertCount(1, $log->statements);
        foreach ([0, 499, 999] as $i) {
            self::assertSame($countries[$i]->id, $this->countryNamed($countries[$i]->code)?->id, 'each entity has the key of its own row');
        }
    }

    public function testInsertSplitsTheBatchesOverTheParameterLimit(): void
    {
        $log = $this->log();
        $this->database->insert(...array_map(static fn (int $i) => new Country("C$i", 'x'), range(1, 40_000)));

        self::assertCount(2, $log->statements);
        self::assertSame(40_003, $this->database->from(Country::class)->count());
    }

    public function testInsertKeepsTheOrderNeededByForeignKeys(): void
    {
        $this->database->pdo->exec('CREATE TEMP TABLE categories (id SERIAL PRIMARY KEY, name TEXT NOT NULL, parent_id INT NULL REFERENCES categories (id)) ON COMMIT DROP');
        $log = $this->log();
        $root = new Category('root');
        $this->database->insert($root, $a = new Category('a', $root), $b = new Category('b', $root), new Category('a.1', $a), new Category('b.1', $b));

        self::assertCount(3, $log->statements, 'one per level');
        $paths = $this->database->from(Category::class)->orderBy(static fn (Category $c) => $c->name)->select(static fn (Category $c) => [$c->name, $c->parent?->name])->toList();
        self::assertSame([['a', 'root'], ['a.1', 'a'], ['b', 'root'], ['b.1', 'b'], ['root', null]], $paths);
    }

    public function testVersionDetectsConcurrentWrites(): void
    {
        $profile = new Profile($this->user('Ken'), 'Unix');
        $this->database->insert($profile);
        self::assertSame(1, $profile->version);

        $other = $this->profileOf('Ken');
        $other->bio = 'Go';
        $this->database->update($other);
        self::assertSame(2, $other->version);
        $this->database->update($other); // its version followed the write

        $profile->bio = 'B';
        foreach (['update', 'delete'] as $method) {
            try {
                $this->database->$method($profile);
                self::fail("$method() must not write a stale entity");
            } catch (StaleEntityException $e) {
                self::assertSame($profile, $e->entity);
            }
        }
        self::assertSame(['Go', 3], [$this->profileOf('Ken')->bio, $this->profileOf('Ken')->version]);

        $this->database->delete($other);
        self::assertSame(2, $this->database->from(Profile::class)->count());
    }

    public function testTrackerFollowsTheVersion(): void
    {
        $profile = $this->profileOf('Ada');
        $changes = $this->database->track($profile);
        $profile->bio = 'one';
        self::assertSame(1, $changes->save());
        self::assertSame(0, $changes->save());
        $profile->bio = 'two';
        self::assertSame(1, $changes->save());
        self::assertSame(3, $this->profileOf('Ada')->version);
    }

    public function testSetBasedUpdateIncrementsTheVersion(): void
    {
        $profile = $this->profileOf('Ada');
        $this->database->from(Profile::class)->update(static fn (Profile $p) => ['bio' => 'reset']);

        $this->expectException(StaleEntityException::class);
        $this->database->update($profile);
    }

    public function testLinkAndUnlinkAManyToManyRelation(): void
    {
        $ken = $this->user('Ken');
        $tags = $this->database->from(Tag::class)->orderBy(static fn (Tag $t) => $t->id)->toList();

        self::assertSame(3, $this->database->link($ken, static fn (User $u) => $u->tags, ...$tags));
        self::assertSame(0, $this->database->link($ken, static fn (User $u) => $u->tags, $tags[0]), 'the link exists already');
        self::assertSame(2, $this->database->unlink($ken, static fn (User $u) => $u->tags, $tags[0], $tags[2]));

        $tagsOfKen = $this->database->from(User::class)->where(static fn (User $u) => 'Ken' === $u->firstName)->include(static fn (User $u) => $u->tags)->first()->tags ?? [];
        self::assertSame(['kernel'], array_column($tagsOfKen, 'name'));
    }

    public function testLinkNeedsAManyToManyRelation(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Expected a many-to-many relation');
        $this->database->link($this->user('Ken'), static fn (User $u) => $u->orders);
    }

    public function testLinkChecksTheClassOfTheTargets(): void
    {
        $ken = $this->user('Ken');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a App\Tag, App\User given');
        $this->database->link($ken, static fn (User $u) => $u->tags, $ken);
    }

    /** The statements of the database from now on, in the same transaction. */
    private function log(): StatementLog
    {
        $log = new StatementLog();
        $this->database = new Database($this->database->pdo, self::cacheDir(), logger: $log);

        return $log;
    }

    private function profileOf(string $firstName): Profile
    {
        $profile = $this->database->from(Profile::class)->where(static fn (Profile $p) => $p->user->firstName === $firstName)->include(static fn (Profile $p) => $p->user)->first();

        return $profile ?? throw new \LogicException("No profile of $firstName");
    }

    private function user(string $firstName): User
    {
        $user = $this->database->from(User::class)->where(static fn (User $u) => $u->firstName === $firstName)->first();

        return $user ?? throw new \LogicException("No user $firstName");
    }

    private function countryNamed(string $code): ?Country
    {
        return $this->database->from(Country::class)->where(static fn (Country $c) => $c->code === $code)->first();
    }

    /** @return list<int> */
    private function amounts(): array
    {
        return $this->database->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->select(static fn (Order $o) => $o->amount)->toList();
    }
}
