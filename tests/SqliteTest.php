<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use App\UserStatus;
use Eyrie\Database;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\MigrationException;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\Fixtures\Lite\Event;
use Eyrie\Tests\Fixtures\Lite\Place;
use PHPUnit\Framework\Attributes\DataProvider;

/** What is specific to SQLite. The integration tests also run on it: make test-sqlite. */
final class SqliteTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures/Lite';

    private Database $database;

    protected function setUp(): void
    {
        $this->database = new Database(new \PDO('sqlite::memory:'), self::cacheDir());
        $this->database->createTables([self::FIXTURES]);
    }

    public function testTheTablesAreStrict(): void
    {
        self::assertSame([
            [<<<'SQL'
                CREATE TABLE "events" (
                    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                    "day" TEXT NOT NULL,
                    "opens_at" TEXT NOT NULL,
                    "starts_at" TEXT NOT NULL,
                    "place_id" INTEGER,
                    "price" REAL NOT NULL DEFAULT 9.5,
                    "tags" TEXT NOT NULL,
                    "open" INTEGER NOT NULL DEFAULT true,
                    "created_at" TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%f', 'now') || '000+00:00'),
                    FOREIGN KEY ("place_id") REFERENCES "places" ("id")
                ) STRICT
                SQL],
            [<<<'SQL'
                CREATE TABLE "places" (
                    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                    "label" TEXT GENERATED ALWAYS AS (upper(name)) STORED,
                    "name" TEXT NOT NULL,
                    UNIQUE ("name")
                ) STRICT
                SQL],
        ], $this->database->fetchAll("SELECT sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name", []));
        self::assertSame([['events_day_idx'], ['events_place_id_idx']], $this->database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL AND sql NOT LIKE '%WHERE%' ORDER BY name", []));
        self::assertSame([], $this->migrations()->check());

        $this->expectException(\PDOException::class);
        $this->database->execute('INSERT INTO places (id, name) VALUES (?, ?)', ['one', 'x']);
    }

    public function testDatesAreStoredInOrder(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->database->insert($place = new Place('Rex'));
            foreach (['2026-03-29 01:30:00', '2026-12-16 00:30:00', '2026-07-01 23:45:00.25'] as $date) {
                $this->database->insert(new Event(new \DateTimeImmutable($date), $place));
            }
            self::assertSame([
                ['2026-03-29', '2026-03-29 01:30:00.000000', '2026-03-29 00:30:00.000000+00:00'],
                ['2026-07-01', '2026-07-01 23:45:00.250000', '2026-07-01 21:45:00.250000+00:00'],
                ['2026-12-16', '2026-12-16 00:30:00.000000', '2026-12-15 23:30:00.000000+00:00'],
            ], $this->database->fetchAll('SELECT day, opens_at, starts_at FROM events ORDER BY starts_at', []));

            $events = $this->database->from(Event::class);
            $day = new \DateTimeImmutable('2026-07-01 15:00:00', new \DateTimeZone('Asia/Tokyo'));
            $instant = new \DateTimeImmutable('2026-07-01T21:45:00.25Z');
            self::assertSame(1, $events->where(static fn (Event $e) => $e->day === $day)->count(), 'the day of the date, in its own time zone');
            self::assertSame(2, $events->where(static fn (Event $e) => $e->day >= $day)->count());
            self::assertSame(1, $events->where(static fn (Event $e) => \in_array($e->day, [$day], true))->count());
            self::assertSame(1, $events->where(static fn (Event $e) => $e->startsAt == $instant)->count());
            self::assertSame(3, $events->where(static fn (Event $e) => $e->opensAt == $e->startsAt)->count(), 'the same instant, stored in two ways');
            self::assertSame(1, $events->where(static fn (Event $e) => $e->day == $e->startsAt->modify('-30 minutes'))->count());
            self::assertSame('2026-07-01 00:00 Europe/Paris', $events->where(static fn (Event $e) => $e->day === $day)->first()?->day->format('Y-m-d H:i e'));

            self::assertSame(3, $events->update(static fn (Event $e) => ['day' => $e->startsAt->modify('+1 day'), 'opensAt' => $day]));
            self::assertSame([['2026-03-30', '2026-07-01 15:00:00.000000'], ['2026-07-02', '2026-07-01 15:00:00.000000'], ['2026-12-17', '2026-07-01 15:00:00.000000']], $this->database->fetchAll('SELECT day, opens_at FROM events ORDER BY day', []));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testValuesKeepTheirMeaning(): void
    {
        $this->database->insert($place = new Place('École'), new Event(new \DateTimeImmutable('2026-01-01'), $place, 2.5, ['zeta' => 1, 'a' => [2.0, ['y' => 1, 'x' => 2]]]), new Event(new \DateTimeImmutable('2026-01-02'), null, 0.1 + 0.2));
        $events = $this->database->from(Event::class);
        $half = 1.5;
        self::assertSame(1, $events->where(static fn (Event $e) => $e->price * 2 > $half)->count(), 'a float is a number, not a text');
        self::assertSame(0.1 + 0.2, $events->orderByDescending(static fn (Event $e) => $e->id)->first()?->price);
        self::assertSame(['2.5 €', '0.3 €'], $events->orderBy(static fn (Event $e) => $e->id)->select(static fn (Event $e) => $e->price.' €')->toList());
        $tags = ['a' => [2.0, ['x' => 2, 'y' => 1]], 'zeta' => 1];
        self::assertSame(1, $events->where(static fn (Event $e) => $e->tags == $tags)->count(), 'the order of the keys does not matter');
        self::assertSame([true, false], $events->orderBy(static fn (Event $e) => $e->id)->select(static fn (Event $e) => null !== $e->place)->toList());
        self::assertSame([1, 2], array_column($events->orderBy(static fn (Event $e) => $e->place?->name)->toList(), 'id'), 'null comes last');
        self::assertSame([2, 1], array_column($events->orderByDescending(static fn (Event $e) => $e->place?->name)->toList(), 'id'), 'and first in descending order');

        $places = $this->database->from(Place::class);
        self::assertSame(['école'], $places->select(static fn (Place $p) => mb_strtolower($p->name))->toList());
        foreach (['éc' => 0, 'Éc' => 1, 'é' => 0, 'École' => 1, '' => 1] as $start => $count) {
            self::assertSame($count, $places->where(static fn (Place $p) => str_starts_with($p->name, $start))->count(), "starts with \"$start\"");
        }
        self::assertSame(1, $places->where(static fn (Place $p) => str_ends_with($p->name, ''))->count());
    }

    public function testTheKeyOfADeletedRowIsNotGivenAgain(): void
    {
        $this->database->insert(new Place('a'), $last = new Place('b'));
        $this->database->delete($last);
        $this->database->insert($new = new Place('c'));
        self::assertSame(3, $new->id);
    }

    public function testForeignKeysAreChecked(): void
    {
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        $this->database->insert(new Event(new \DateTimeImmutable(), $this->database->reference(Place::class, 42)));
    }

    public function testSeveralEntitiesAreInsertedOrNone(): void
    {
        try {
            $this->database->insert(new Place('a'), new Place('b'), new Place('a'));
            self::fail('the name is unique');
        } catch (\PDOException) {
            self::assertSame(0, $this->database->from(Place::class)->count());
        }
    }

    public function testForUpdateHasNoClause(): void
    {
        $places = $this->database->from(Place::class);
        self::assertSame([], $this->database->transaction(static fn () => $places->forUpdate()->toList()));
        self::assertStringNotContainsString('FOR UPDATE', $places->forUpdate()->toSql()[0]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('forUpdate() needs a transaction');
        $places->forUpdate()->toList();
    }

    /** @return iterable<string, array{\Closure(Database): mixed, string}> */
    public static function refused(): iterable
    {
        yield 'procedure' => [static fn (Database $db) => $db->call('close_month'), 'call() needs PostgreSQL: SQLite has no stored code'];
        yield 'function returning rows' => [static fn (Database $db) => $db->from(Place::class, function: 'near'), 'from(function: ...) needs PostgreSQL'];
        yield 'skipped locks' => [static fn (Database $db) => $db->from(Place::class)->forUpdate(skipLocked: true), 'forUpdate(skipLocked: true) needs PostgreSQL'];
        yield 'function without attribute' => [static fn (Database $db) => $db->fetchAll("SELECT eyrie_call('system', 'ls')", []), 'system has no #[SqlFunction]'];
        yield 'method without attribute' => [static fn (Database $db) => $db->fetchAll("SELECT eyrie_call('".self::class."::refused')", []), '::refused has no #[SqlFunction]'];
    }

    /** @param \Closure(Database): mixed $work */
    #[DataProvider('refused')]
    public function testWhatNeedsPostgresIsRefused(\Closure $work, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $work($this->database);
    }

    public function testATriggerIsRefused(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('has a trigger: it needs PostgreSQL');
        $this->database->createTables([__DIR__.'/Fixtures/Code/Before']);
    }

    public function testTheDriverIsTheOneOfTheConnection(): void
    {
        $sqlite = new Database(static fn () => new \PDO('sqlite::memory:'), self::cacheDir(), driver: 'sqlite');
        $sqlite->createTables([self::FIXTURES]);
        self::assertSame(0, $sqlite->from(Place::class)->count());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("new Database(..., driver: 'sqlite')");
        new Database(static fn () => new \PDO('sqlite::memory:'), self::cacheDir())->from(Place::class)->count();
    }

    public function testBothDatabasesUseTheSameCache(): void
    {
        $query = static fn (Database $db) => $db->from(User::class)->where(static fn (User $u) => str_starts_with($u->email, 'a') && UserStatus::Active === $u->status)->toSql()[0];
        $postgres = $query(self::db());
        self::assertStringContainsString('LIKE ?', $postgres);
        self::assertStringContainsString('INSTR(t0."email", ?) = 1', $query($this->database));
        self::assertSame($postgres, $query(self::db()));
    }

    public function testTheSchemaIsCompared(): void
    {
        $pdo = $this->database->pdo;
        $pdo->exec(<<<'SQL'
            DROP TABLE events; DROP TABLE places;
            CREATE TABLE places (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE events (id TEXT PRIMARY KEY, day TEXT NOT NULL, opens_at TEXT NOT NULL, price REAL NOT NULL DEFAULT 1, open INTEGER NOT NULL DEFAULT TRUE, tags TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%f', 'now') || '000+00:00'));
            SQL);
        $check = $this->migrations()->check();
        self::assertSame('ALTER TABLE "events" ADD COLUMN "place_id" INTEGER REFERENCES "places" ("id");', $check[0]);
        self::assertSame('CREATE INDEX "events_day_idx" ON "events" ("day");', $check[1]);
        self::assertStringContainsString('WHERE', $check[3]);
        self::assertSame('-- SQLite cannot change the table "events", which must be created again: "id" is TEXT, and not INTEGER; the column "starts_at" is missing; the default value of "price" is 1.', $check[4]);
        self::assertSame('CREATE UNIQUE INDEX "places_name_key" ON "places" ("name");', $check[5]);
        self::assertSame('-- SQLite cannot change the table "places", which must be created again: the column "label" is missing; "name" can be null.', $check[6]);
        self::assertCount(7, $check);
        self::assertSame([], new Migrations($this->database, '/none', [self::FIXTURES], ignoredTables: ['events', 'places'])->check());
    }

    public function testMigrationsAreWrittenByHand(): void
    {
        $directory = self::cacheDir().'-migrations';
        @mkdir($directory);
        file_put_contents($directory.'/1_colors.sql', "CREATE TABLE colors (name TEXT PRIMARY KEY) STRICT;\nINSERT INTO colors VALUES ('red');");
        file_put_contents($directory.'/2_broken.sql', "INSERT INTO colors VALUES ('blue');\nINSERT INTO colors VALUES ('red');");
        $migrations = new Migrations($this->database, $directory, [self::FIXTURES]);
        try {
            $migrations->run();
            self::fail('the second migration fails');
        } catch (MigrationException $e) {
            self::assertStringContainsString('The migration 2_broken failed', $e->getMessage());
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
        self::assertSame([['red']], $this->database->fetchAll('SELECT name FROM colors', []), 'nothing is left of the failed one');
        self::assertSame(['1_colors' => 'missing'], $migrations->status());

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('The migrations of SQLite are not generated');
        $migrations->generate();
    }

    public function testParametersInsideTextsAreLeftAlone(): void
    {
        self::assertSame([['?', 1, 2.5, "it's ?"]], $this->database->fetchAll("SELECT '?', ?, /* ? */ ? + 0, 'it''s ?' -- ?", [1, 2.5]));
    }

    public function testPagesWithoutLimit(): void
    {
        $this->database->insert(new Place('a'), new Place('b'), new Place('c'));
        self::assertSame(['b', 'c'], $this->database->from(Place::class)->orderBy(static fn (Place $p) => $p->id)->skip(1)->select(static fn (Place $p) => $p->name)->toList());
    }

    private function migrations(): Migrations
    {
        return new Migrations($this->database, '/none', [self::FIXTURES]);
    }
}
