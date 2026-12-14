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
use App\User;
use App\UserStatus;
use Eyrie\Database;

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
