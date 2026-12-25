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
use Eyrie\Tests\Fixtures\Account;
use Eyrie\Tests\Fixtures\Category;
use Eyrie\Tests\Fixtures\Draft;
use Eyrie\Tests\Fixtures\Hooked;
use Eyrie\Tests\Fixtures\StatementLog;

/** Writes against PostgreSQL. Each test runs in a transaction rolled back afterwards. */
final class WriteIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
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

    public function testHooksDoNotRunOnTheValuesOfTheDatabase(): void
    {
        self::tables($this->database, __DIR__.'/Fixtures/Hooked.php');
        $this->database->insert($hooked = new Hooked(' ada '));
        self::assertSame([['ada!', 'secret']], $this->database->fetchAll('SELECT name, secret FROM hooked', []));

        $loaded = $this->database->from(Hooked::class)->first() ?? self::fail();
        self::assertSame(['ADA!', 'ADA! '.$hooked->id, 'secret'], [$loaded->name, $loaded->label, $loaded->secret()]);
        self::assertSame(0, $this->database->track($loaded)->save());
        $this->database->update($loaded);
        self::assertSame([['ada!']], $this->database->fetchAll('SELECT name FROM hooked', []));
    }

    public function testFloatsKeepTheirDigits(): void
    {
        $floats = [0.1 + 0.2, 1234567.891234567, 1 / 3, 2.0, 1.5e300, -0.1];
        self::assertSame([$floats], $this->database->fetchAll('SELECT '.implode(', ', array_fill(0, \count($floats), self::isMysql() ? 'CAST(? AS DOUBLE)' : 'CAST(? AS DOUBLE PRECISION)')), $floats));
        self::assertSame([[2]], $this->database->fetchAll(self::isMysql() ? 'SELECT CAST(? AS SIGNED)' : 'SELECT CAST(? AS INTEGER)', [2.0]));
    }

    public function testAPropertyThatIsNotMappedIsNeitherReadNorWritten(): void
    {
        self::tables($this->database, __DIR__.'/Fixtures/Draft.php');
        $draft = new Draft('Eyrie');
        $draft->onSave = strtoupper(...);
        $this->database->insert($draft);

        $loaded = $this->database->from(Draft::class)->first() ?? self::fail();
        self::assertSame(['Eyrie', null], [$loaded->title, $loaded->onSave]);
        $this->database->update($loaded);
    }

    public function testAValueThatTheDatabaseCannotStoreIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A value of type array cannot be sent to the database');
        $this->database->execute('UPDATE users SET email = ?', [['a']]);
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

    public function testARelationWithADefaultValueIsNotErased(): void
    {
        $account = $this->database->from(Account::class)->where(static fn (Account $a) => null !== $a->country)->first() ?? self::fail();
        $account->email = 'changed@example.com';
        $this->database->update($account);

        $updated = $this->database->from(Account::class)->include(static fn (Account $a) => $a->country)->where(static fn (Account $a) => 'changed@example.com' === $a->email)->first();
        self::assertNotNull($updated?->country);

        $this->expectExceptionMessageMatches('/must not be accessed before initialization/');
        $account->country; // @phpstan-ignore expr.resultUnused (reading the uninitialized property is the test)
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

        self::isSqlite() || self::assertCount(1, $log->statements);
        foreach ([0, 499, 999] as $i) {
            self::assertSame($countries[$i]->id, $this->countryNamed($countries[$i]->code)?->id, 'each entity has the key of its own row');
        }
    }

    public function testInsertSplitsTheBatchesOverTheParameterLimit(): void
    {
        $log = $this->log();
        $this->database->insert(...array_map(static fn (int $i) => new Country("C$i", 'x'), range(1, 40_000)));

        self::isSqlite() || self::assertCount(2, $log->statements);
        self::assertSame(40_003, $this->database->from(Country::class)->count());
    }

    public function testInsertKeepsTheOrderNeededByForeignKeys(): void
    {
        self::tables($this->database, __DIR__.'/Fixtures/Category.php');
        $log = $this->log();
        $root = new Category('root');
        $this->database->insert($root, $a = new Category('a', $root), $b = new Category('b', $root), new Category('a.1', $a), new Category('b.1', $b));

        self::isSqlite() || self::assertCount(3, $log->statements, 'one per level');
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

    public function testWritesOfSeveralEntitiesAreAtomic(): void
    {
        $this->database->insert($zz = new Country('ZZ', 'Nowhere'));
        $gb = $this->countryNamed('GB') ?? self::fail();
        $error = null;
        try {
            $this->database->delete($zz, $gb);
        } catch (\Throwable $error) {
        }
        self::assertInstanceOf(\PDOException::class, $error, 'users refer to GB');
        self::assertNotNull($this->countryNamed('ZZ'), 'deleted with GB or not at all');

        $profile = new Profile($this->user('Ken'), 'Unix');
        $this->database->insert($profile);
        $stale = $this->profileOf('Ken');
        $this->database->update($this->profileOf('Ken'));
        $zz->name = 'Somewhere';
        try {
            $this->database->update($zz, $stale);
            self::fail('the profile is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame('Nowhere', $this->countryNamed('ZZ')->name);
    }

    public function testAFailedWriteOfSeveralEntitiesPutsBackTheirVersion(): void
    {
        $this->database->insert($ken = new Profile($this->user('Ken'), 'Unix'), new Profile($this->user('Alan'), 'Turing'));
        $stale = $this->profileOf('Alan');
        $this->database->update($this->profileOf('Alan'));
        $ken->bio = 'Go';
        try {
            $this->database->update($ken, $stale);
            self::fail('the profile of Alan is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame(1, $ken->version, 'the rolled back write does not keep its version');
        $this->database->update($ken);
        self::assertSame(['Go', 2], [$this->profileOf('Ken')->bio, $ken->version]);

        $changes = $this->database->track($ken, $stale);
        $ken->bio = 'C';
        $stale->bio = 'Lisp';
        try {
            $changes->save();
            self::fail('the profile of Alan is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame(2, $ken->version);
        $again = $this->database->track($ken);
        $ken->bio = 'Rust';
        self::assertSame(1, $again->save(), 'saved again, as no one else changed it');
    }

    public function testTrackerSavesAllTheChangesOrNone(): void
    {
        $profile = new Profile($this->user('Ken'), 'Unix');
        $this->database->insert($profile);
        $zz = new Country('ZZ', 'Nowhere');
        $this->database->insert($zz);
        $changes = $this->database->track($zz, $stale = $this->profileOf('Ken'));
        $this->database->update($this->profileOf('Ken'));
        $zz->name = 'Somewhere';
        $stale->bio = 'Go';
        try {
            $changes->save();
            self::fail('the profile is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame('Nowhere', $this->countryNamed('ZZ')?->name);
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
