<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\MigrationException;
use Eyrie\Schema\Migrations;
use Eyrie\Schema\SqliteSchema;
use Eyrie\Tests\Fixtures\Lite\Event;
use Eyrie\Tests\Fixtures\Lite\Place;
use PHPUnit\Framework\Attributes\DataProvider;

/** The generated migrations of SQLite, which creates a table again to change most of its columns. */
final class SqliteMigrationsTest extends TestCase
{
    private Database $database;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/eyrie-sqlite-'.bin2hex(random_bytes(4));
        $this->database = new Database(new \PDO('sqlite::memory:'), self::cacheDir());
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        @rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string}> */
    public static function changes(): iterable
    {
        yield 'every kind of change' => ['Before', 'After'];
        yield 'several columns' => ['SeveralBefore', 'SeveralAfter'];
        yield 'fewer attributes' => ['Declared', 'Undeclared'];
        yield 'more attributes' => ['Undeclared', 'Declared'];
    }

    #[DataProvider('changes')]
    public function testTheMigrationGivesTheTablesOfTheEntities(string $before, string $after): void
    {
        $this->generateAndRun($this->migrations(__DIR__.'/Fixtures/Schema/'.$before), '1');
        $migrations = $this->migrations(__DIR__.'/Fixtures/Schema/'.$after);
        self::assertNotSame([], $migrations->check());
        $this->generateAndRun($migrations, '2');

        self::assertSame([], $migrations->check());
        $again = $migrations->generate('3');
        self::assertSame('', null === $again ? '' : trim((string) preg_replace('/^--.*$/m', '', (string) file_get_contents($again))), 'only comments are left');
    }

    public function testATableIsCreatedAgainWithEverythingItHolds(): void
    {
        // written by hand: types of other tools, and what no property tells
        $this->database->pdo->exec(<<<'SQL'
            CREATE TABLE places (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50), stars INT NOT NULL DEFAULT 3, owner_id INTEGER REFERENCES owners (id) ON DELETE SET NULL, UNIQUE (name, stars));
            CREATE TABLE owners (id INTEGER PRIMARY KEY);
            CREATE TABLE visits (place_id INTEGER NOT NULL REFERENCES places (id) ON DELETE CASCADE, day TEXT NOT NULL);
            CREATE TABLE log (line TEXT);
            CREATE INDEX stars ON places (stars) WHERE stars > 3;
            CREATE TRIGGER logged AFTER INSERT ON places BEGIN INSERT INTO log VALUES (new.name); END;
            CREATE VIEW names AS SELECT name FROM places;
            INSERT INTO owners VALUES (7);
            INSERT INTO places (id, name, stars, owner_id) VALUES (1, 'Rex', 5, 7), (2, 'Ritz', 1, NULL), (9, 'Gone', 1, NULL);
            DELETE FROM places WHERE id = 9;
            INSERT INTO visits VALUES (1, 'monday'), (2, 'tuesday');
            SQL);
        $migrations = $this->migrations(__DIR__.'/Fixtures/Lite/Place.php');
        $sql = $this->generateAndRun($migrations, 'places');

        self::assertStringContainsString(SqliteSchema::WITHOUT_KEYS."\n\n-- SQLite changes \"label\", \"name\" by creating the table again, with its rows.\n-- Fails if a row has no value: UPDATE \"places\" first, to fill \"name\".\nCREATE TABLE \"eyrie_new_places\"", $sql);
        self::assertSame([], $migrations->check());
        self::assertSame([[1, 'Rex', 5, 7, 'REX'], [2, 'Ritz', 1, null, 'RITZ']], $this->rows('SELECT id, name, stars, owner_id, label FROM places ORDER BY id'));
        self::assertSame([['monday'], ['tuesday']], $this->rows('SELECT day FROM visits ORDER BY day'), 'the rows that refer to the table are kept');
        self::assertSame([['Rex'], ['Ritz']], $this->rows('SELECT name FROM names ORDER BY name'));
        self::assertSame([['INTEGER', 1, '3']], $this->rows("SELECT type, \"notnull\", dflt_value FROM pragma_table_info('places') WHERE name = 'stars'"));
        self::assertSame([['owners', 'SET NULL']], $this->rows("SELECT \"table\", on_delete FROM pragma_foreign_key_list('places')"));

        $this->database->insert($new = new Place('Astoria'));
        self::assertSame(10, $new->id, 'the key of a deleted row is not given again');
        self::assertContains(['Astoria'], $this->rows('SELECT line FROM log'), 'the trigger is kept');
        self::assertSame([['stars']], $this->rows("SELECT name FROM pragma_index_list('places') WHERE partial"));
        self::assertSame([['name,stars']], $this->rows("SELECT group_concat(i.name) FROM pragma_index_list('places') l, pragma_index_info(l.name) i WHERE l.origin = 'u'"));
        $this->database->execute('DELETE FROM places WHERE id = ?', [1]);
        self::assertSame([['tuesday']], $this->rows('SELECT day FROM visits'), 'the foreign keys work again');
    }

    public function testTheDatesOfAnotherToolAreConverted(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->database->createTables([__DIR__.'/Fixtures/Lite/Place.php']);
            $this->database->pdo->exec(<<<'SQL'
                CREATE TABLE events (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, day DATE NOT NULL, opens_at DATETIME NOT NULL, starts_at DATETIME NOT NULL, place_id INTEGER DEFAULT NULL, price NUMERIC(10, 2) DEFAULT 9.5 NOT NULL, tags CLOB NOT NULL, open BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, FOREIGN KEY (place_id) REFERENCES places (id) DEFERRABLE INITIALLY DEFERRED);
                INSERT INTO events (day, opens_at, starts_at, tags, created_at) VALUES ('2026-07-01', '2026-07-01 10:00:00', '2026-07-01 12:00:00', '[]', '2026-01-01 00:00:00');
                SQL);
            $migrations = $this->migrations(__DIR__.'/Fixtures/Lite');
            $path = (string) $migrations->generate('events');
            $sql = (string) file_get_contents($path);
            self::assertStringContainsString('-- The definition of "events" has DEFERRABLE, which Eyrie does not write: add it below, or it is lost.', $sql);
            self::assertStringContainsString('-- CREATE TABLE "eyrie_new_events"', $sql, 'the developer decides');
            file_put_contents($path, (string) preg_replace('/^-- (?=CREATE TABLE|    |\) STRICT|INSERT|DELETE|DROP|ALTER)/m', '', $sql));
            $migrations->run();

            self::assertSame([], $migrations->check());
            self::assertSame([['2026-07-01', '2026-07-01 10:00:00.000000', '2026-07-01 10:00:00.000000+00:00', 9.5, 1]], $this->rows('SELECT day, opens_at, starts_at, price, open FROM events'));
            $event = $this->database->from(Event::class)->first();
            self::assertSame(['2026-07-01 12:00', true], [$event?->startsAt->format('Y-m-d H:i'), $event?->open]);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testAMigrationThatFailsChangesNothing(): void
    {
        $this->database->pdo->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO places VALUES (1, NULL); CREATE TABLE visits (place_id INTEGER REFERENCES places (id)); INSERT INTO visits VALUES (1)');
        $migrations = $this->migrations(__DIR__.'/Fixtures/Lite/Place.php');
        $migrations->generate('places');
        try {
            $migrations->run();
            self::fail('a name is missing');
        } catch (MigrationException $e) {
            self::assertStringContainsString('NOT NULL constraint failed', $e->getMessage());
        }
        self::assertSame([[1, null]], $this->rows('SELECT id, name FROM places'));
        self::assertSame([[1]], $this->rows('PRAGMA foreign_keys'));
        self::assertSame([], $this->rows("SELECT name FROM sqlite_master WHERE name LIKE 'eyrie_new%'"));
    }

    public function testARowThatRefersToNothingCancelsTheMigration(): void
    {
        $this->database->pdo->exec('CREATE TABLE places (id INTEGER PRIMARY KEY); CREATE TABLE visits (place_id INTEGER REFERENCES places (id)); INSERT INTO places VALUES (1); INSERT INTO visits VALUES (1)');
        mkdir($this->directory);
        file_put_contents($this->directory.'/1.sql', SqliteSchema::WITHOUT_KEYS."\nDELETE FROM places;");
        try {
            $this->migrations(__DIR__.'/Fixtures/Lite')->run();
            self::fail('a visit has no place');
        } catch (MigrationException $e) {
            self::assertSame('The migration 1 was cancelled: 1 row(s) of "visits" refer to a row of "places" that does not exist', $e->getMessage());
        }
        self::assertSame([[1]], $this->rows('SELECT id FROM places'));

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('it cannot run in a transaction');
        $this->database->transaction(fn () => $this->migrations(__DIR__.'/Fixtures/Lite')->run());
    }

    public function testAComputedColumnIsWrittenAsAComment(): void
    {
        $this->database->pdo->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, name TEXT NOT NULL, label TEXT); CREATE UNIQUE INDEX n ON places (name)');
        $check = $this->migrations(__DIR__.'/Fixtures/Lite/Place.php')->check();
        self::assertCount(1, $check);
        self::assertStringContainsString("-- \"label\" becomes a computed column: this loses its current values.\n-- CREATE TABLE", $check[0]);

        // another expression is computed again: nothing is lost
        $this->database->pdo->exec("DROP TABLE places;\nCREATE TABLE places (\n id INTEGER PRIMARY KEY,\n name TEXT NOT NULL,\n label TEXT GENERATED ALWAYS AS (lower(name)) STORED\n); CREATE UNIQUE INDEX n ON places (name); INSERT INTO places (name) VALUES ('Rex')");
        $this->generateAndRun($this->migrations(__DIR__.'/Fixtures/Lite/Place.php'), 'label');
        self::assertSame([['REX']], $this->rows('SELECT label FROM places'));
    }

    public function testRemovedEntitiesAreProposed(): void
    {
        $this->generateAndRun($this->migrations(__DIR__.'/Fixtures/Lite'), '1');
        $path = (string) $this->migrations(__DIR__.'/Fixtures/Lite/Place.php')->generate('2');
        self::assertStringContainsString("-- No entity uses the table \"events\".\n-- Removed? This loses its data: DROP TABLE \"events\";", (string) file_get_contents($path));

        $this->database->pdo->exec('CREATE TABLE other (id INTEGER)');
        self::assertStringContainsString('"other", which Eyrie did not create', implode("\n", $this->migrations(__DIR__.'/Fixtures/Lite')->check(detectRemovedEntities: true)));
    }

    private function migrations(string $path): Migrations
    {
        return new Migrations($this->database, $this->directory, [$path]);
    }

    private function generateAndRun(Migrations $migrations, string $name): string
    {
        $path = $migrations->generate($name) ?? self::fail('the tables change');
        // two migrations of the same second are run in the order of their names
        $migrations->run();

        return (string) file_get_contents($path);
    }

    /** @return list<list<int|float|string|bool|null>> */
    private function rows(string $sql): array
    {
        return $this->database->fetchAll($sql, []);
    }
}
