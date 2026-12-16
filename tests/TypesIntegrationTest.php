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
use Carbon\CarbonImmutable;
use Eyrie\Database;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\Fixtures\Email;
use Eyrie\Tests\Fixtures\Money;
use Eyrie\Tests\Fixtures\Text;
use Eyrie\Tests\Fixtures\Types\Parcel;
use Eyrie\Tests\Fixtures\Types\Stop;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/** JSON, dates, value objects, references and conditions on a list, on the tables that the migrations create. */
final class TypesIntegrationTest extends TestCase
{
    private Database $database;
    private Parcel $parcel;

    protected function setUp(): void
    {
        $this->database = self::database();
        $this->database->pdo->beginTransaction();
        self::isPostgres() && $this->database->pdo->exec('CREATE SCHEMA types; SET LOCAL search_path TO types, public');
        self::isMysql() ? self::tables($this->database, __DIR__.'/Fixtures/Types') : $this->database->pdo->exec(implode("\n", $this->migrations()->check()));
        $this->parcel = new Parcel(
            Uuid::fromString('0197c1a0-0000-7000-8000-000000000001'),
            Money::fromCents(1250),
            new Email('ada@example.com'),
            Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV'),
            ['color' => 'red', 'sizes' => [1, 2.0], 'note' => 'é/"'],
            null,
            new \DateTime('2026-03-01 10:00:00.5'),
            CarbonImmutable::parse('2026-03-02 08:30:00'),
        );
        $this->database->insert($this->parcel);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->rollBack();
        }
    }

    public function testTheColumnsFollowTheTypes(): void
    {
        self::assertSame([], $this->migrations()->check());
        self::needsPostgres('the rest reads its catalog');
        self::assertSame(
            [['code', 'uuid'], ['contact', 'text'], ['id', 'uuid'], ['options', 'jsonb'], ['price', 'bigint'], ['received_at', 'timestamp with time zone'], ['sent_at', 'timestamp with time zone'], ['tags', 'jsonb']],
            $this->database->fetchAll("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'parcels' ORDER BY column_name", []),
        );
    }

    public function testTheValuesAreReadBack(): void
    {
        $loaded = $this->database->from(Parcel::class)->first() ?? self::fail();

        self::assertEquals($this->parcel, $loaded);
        self::assertSame(self::isMariadb() ? $this->parcel->options : ['note' => 'é/"', 'color' => 'red', 'sizes' => [1, 2.0]], $loaded->options, 'JSONB orders the keys, MariaDB keeps the text');
        self::assertInstanceOf(CarbonImmutable::class, $loaded->receivedAt);
        self::assertSame(0, $this->database->track($loaded)->save());
    }

    public function testChangesInsideAValueAreTracked(): void
    {
        $changes = $this->database->track($this->parcel);
        $this->parcel->options['color'] = 'blue';
        $this->parcel->tags = ['fragile'];
        $this->parcel->sentAt->modify('+1 day');
        self::assertSame(1, $changes->save());

        $loaded = $this->database->from(Parcel::class)->first() ?? self::fail();
        self::assertSame(['blue', ['fragile'], '2026-03-02'], [$loaded->options['color'], $loaded->tags, $loaded->sentAt->format('Y-m-d')]);
    }

    /** @return iterable<string, array{\Closure(Parcel): bool}> */
    public static function conditions(): iterable
    {
        $id = Uuid::fromString('0197c1a0-0000-7000-8000-000000000001');
        $limit = Money::fromCents(1000);
        $contact = new Email('ada@example.com');
        $codes = [new Ulid(), Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV')];
        $options = ['sizes' => [1, 2.0], 'note' => 'é/"', 'color' => 'red'];
        $date = CarbonImmutable::parse('2026-03-01');
        // the objects are compared by value: == in PHP
        yield 'identifier' => [static fn (Parcel $p) => $p->id == $id];
        yield 'order of a value' => [static fn (Parcel $p) => $p->price > $limit];
        yield 'property of a value' => [static fn (Parcel $p) => $p->contact == $contact];
        yield 'list of values' => [static fn (Parcel $p) => \in_array($p->code, $codes)];
        yield 'JSON' => [static fn (Parcel $p) => $p->options == $options];
        yield 'null JSON' => [static fn (Parcel $p) => null === $p->tags];
        yield 'date' => [static fn (Parcel $p) => $p->sentAt > $date && '2026-03-02' === $p->receivedAt?->format('Y-m-d')];
    }

    /** @param \Closure(Parcel): bool $condition */
    #[DataProvider('conditions')]
    public function testValuesInClosures(\Closure $condition): void
    {
        self::assertTrue($condition($this->parcel));
        self::assertTrue($this->database->from(Parcel::class)->any($condition));
    }

    public function testValuesInProjectionsAndUpdates(): void
    {
        $price = Money::fromCents(99);
        $parcels = $this->database->from(Parcel::class);
        self::assertSame(1, $parcels->update(static fn (Parcel $p) => ['price' => $price, 'options' => ['a' => 1]]));

        self::assertEquals([$price, ['a' => 1]], $parcels->select(static fn (Parcel $p) => [$p->price, $p->options])->first());
        self::assertEquals($price, $parcels->max(static fn (Parcel $p) => $p->price));
        self::isMysql() || self::assertSame(1, $parcels->where(static fn (Parcel $p) => '1' === Text::json($p->options, 'a'))->count()); // its ->> needs a path
    }

    public function testRelationsUseTheIdentifierObject(): void
    {
        $this->database->insert(new Stop($this->parcel, 'Paris'), new Stop($this->database->reference(Parcel::class, $this->parcel->id), 'Lyon'));
        $loaded = $this->database->from(Parcel::class)->include(static fn (Parcel $p) => $p->stops, static fn (Stop $s) => $s->parcel)->first() ?? self::fail();

        self::assertSame(['Paris', 'Lyon'], array_column($loaded->stops, 'city'));
        self::assertEquals($this->parcel->id, $loaded->stops[0]->parcel->id);
    }

    public function testAReferenceOnlyKnowsItsKey(): void
    {
        $stop = new Stop($this->parcel, 'Paris');
        $this->database->insert($stop);
        $reference = $this->database->reference(Stop::class, $stop->id);

        self::assertSame($stop->id, $reference->id);
        self::assertSame(1, $this->database->from(Stop::class)->where(static fn (Stop $s) => $s->id === $reference->id)->count());
        $this->database->delete($reference);
        self::assertSame(0, $this->database->from(Stop::class)->count());
    }

    public function testAReferenceIsNeitherReadNorUpdated(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('This Eyrie\Tests\Fixtures\Types\Stop is a reference: only its primary key is known');
        $this->database->update($this->database->reference(Stop::class, 1)); // its default values would overwrite the row
    }

    public function testRelationsAreComparedWithEntities(): void
    {
        $orders = $this->database->from(Order::class);
        $users = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id)->toList();
        $ada = $users[0];
        $britain = $this->database->reference(Country::class, $this->database->from(Country::class)->where(static fn (Country $c) => 'GB' === $c->code)->first()->id ?? 0);

        self::assertSame(2, $orders->where(static fn (Order $o) => $o->user === $ada)->count());
        self::assertSame($orders->count() - 2, $orders->where(static fn (Order $o) => $o->user !== $ada)->count());
        self::assertSame(3, $orders->where(static fn (Order $o) => \in_array($o->user, [$users[0], $users[1]], true))->count());
        self::assertSame(2, $this->database->from(User::class)->where(static fn (User $u) => $u->country === $britain)->count());
        self::assertSame(1, $orders->wherePath('user', '=', $users[1])->count());
        self::assertSame(2, $orders->where(static fn (Order $o) => $o->user === $ada)->update(static fn (Order $o) => ['user' => $users[4]]));
        self::assertSame(0, $orders->where(static fn (Order $o) => $o->user === $ada)->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A App\User is compared with a App\Country');
        $orders->where(static fn (Order $o) => $o->user === $britain)->count(); // @phpstan-ignore identical.alwaysFalse (the mistake that is refused)
    }

    /** @return iterable<string, array{\Closure(User): bool}> */
    public static function lists(): iterable
    {
        $words = ['ada', 'LINUS', 'x'];
        $ranges = [['min' => 20, 'max' => 40], ['min' => 80, 'max' => 90]];
        $nicknames = ['ken', null];
        /** @var list<string> $empty */
        $empty = [];
        yield 'any' => [static fn (User $u) => array_any($words, static fn (string $w) => str_contains($u->email, strtolower($w)))];
        yield 'all' => [static fn (User $u) => array_all($words, static fn (string $w) => !str_contains($u->email, $w))];
        yield 'not any' => [static fn (User $u) => !array_any($words, static fn (string $w) => str_contains($u->email, $w))];
        yield 'elements with keys' => [static fn (User $u) => array_any($ranges, static fn (array $r) => $u->age >= $r['min'] && $u->age < $r['max'])];
        yield 'key of the element' => [static fn (User $u) => array_any($words, static fn (string $w, int $i) => $u->id === $i + 1)];
        yield 'literal list and another variable' => [static fn (User $u) => $u->age > 30 && array_any(['a', 'g'], static fn (string $w) => str_starts_with($u->email, $w) && $u->id > \count($words) - 3)];
        yield 'null elements' => [static fn (User $u) => array_any($nicknames, static fn (?string $n) => $u->nickname === $n)];
        yield 'null elements, negated' => [static fn (User $u) => !array_any($nicknames, static fn (?string $n) => $u->nickname === $n)];
        yield 'nullable column, all' => [static fn (User $u) => array_all(['ken', 'x'], static fn (string $n) => $u->nickname !== $n)];
        yield 'no element, any' => [static fn (User $u) => array_any($empty, static fn (string $w) => $u->email === $w)];
        yield 'no element, all' => [static fn (User $u) => array_all($empty, static fn (string $w) => $u->email === $w)];
        yield 'list in a list' => [static fn (User $u) => array_any([['a', 'm'], ['g']], static fn (array $g) => array_all($g, static fn (string $w) => str_contains($u->email, $w)))];
    }

    /** @param \Closure(User): bool $condition */
    #[DataProvider('lists')]
    public function testConditionsOnAListGiveTheResultOfPhp(\Closure $condition): void
    {
        $users = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id);

        self::assertSame(array_column(array_filter($users->toList(), $condition), 'id'), array_column($users->where($condition)->toList(), 'id'));
    }

    private function migrations(): Migrations
    {
        return new Migrations($this->database, sys_get_temp_dir().'/none', [__DIR__.'/Fixtures/Types']);
    }
}
