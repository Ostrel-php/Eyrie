<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\MigrationException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\TransactionCancelledException;
use Eyrie\Schema\Column;
use Eyrie\Schema\ColumnType;
use Eyrie\Schema\Migrations;
use Eyrie\Schema\MysqlSchema;
use Eyrie\Schema\Table;
use Eyrie\Sql\Mariadb;
use Eyrie\Sql\Mysql;
use Eyrie\Tests\Fixtures\Mysql\Book;
use Eyrie\Tests\Fixtures\Mysql\Shelf;
use Eyrie\Tests\Fixtures\MysqlKey\Ticket;
use Eyrie\Tests\Fixtures\StatementLog;
use PHPUnit\Framework\Attributes\DataProvider;

/** What is specific to MySQL. The integration tests also run on it: make test-mysql. */
final class MysqlTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures/Mysql';

    private Database $database;
    private string $directory;

    protected function setUp(): void
    {
        self::isMysql() || self::markTestSkipped('needs MySQL');
        $this->directory = sys_get_temp_dir().'/eyrie-mysql-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/code', recursive: true);
        $this->database = self::database(seeded: false);
        $this->database->pdo->exec('SET foreign_key_checks = 0');
        foreach (['my_books', 'my_shelves', 'my_tickets', 'my_articles', 'products', 'sheets', 'guests', 'bookings', 'order_lines', 'items', 'eyrie_migrations', 'old'] as $table) {
            $this->database->pdo->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->database->pdo->exec('SET foreign_key_checks = 1');
        foreach (['FUNCTION initials', 'PROCEDURE raise_prices', 'PROCEDURE deadlock'] as $routine) {
            $this->database->pdo->exec('DROP '.str_replace(' ', ' IF EXISTS ', $routine));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            array_map(unlink(...), [...glob($this->directory.'/*.sql') ?: [], ...glob($this->directory.'/code/*.sql') ?: []]);
            rmdir($this->directory.'/code');
            rmdir($this->directory);
        }
    }

    public function testTheTablesHaveTheTypesOfMysql(): void
    {
        $check = $this->migrations()->check();
        self::assertSame(array_map(self::sql(...), [
            <<<'SQL'
                CREATE TABLE `my_books` (
                    `id` BIGINT NOT NULL AUTO_INCREMENT,
                    `label` VARCHAR(20) GENERATED ALWAYS AS (upper(isbn)) STORED NULL,
                    `day` DATE NOT NULL,
                    `opens_at` DATETIME(6) NOT NULL,
                    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                    `isbn` VARCHAR(20) NOT NULL,
                    `title` VARCHAR(255) NOT NULL,
                    `sold_at` DATETIME(6) NOT NULL,
                    `shelf_id` BIGINT NULL,
                    `note` LONGTEXT NOT NULL DEFAULT ('it''s new'),
                    `price` DECIMAL(10,2) NOT NULL DEFAULT 9.5,
                    `tags` JSON NOT NULL,
                    `open` TINYINT(1) NOT NULL DEFAULT true,
                    `stock` BIGINT NOT NULL,
                    `sold` BIGINT NOT NULL,
                    PRIMARY KEY (`id`)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin;
                SQL,
            'CREATE UNIQUE INDEX `my_books_isbn_key` ON `my_books` (`isbn`);',
            'CREATE INDEX `my_books_title_day_idx` ON `my_books` (`title`, `day`);',
            'CREATE INDEX `my_books_shelf_id_idx` ON `my_books` (`shelf_id`);',
        ]), \array_slice($check, 0, 4));
        self::assertSame('ALTER TABLE `my_books` ADD FOREIGN KEY (`shelf_id`) REFERENCES `my_shelves` (`id`);', $check[7]);

        $this->generateAndRun('1');
        self::assertSame([], $this->migrations()->check());
        self::assertNull($this->migrations()->generate('2'), 'MySQL describes the tables as the entities do');
    }

    public function testTheValuesOfAnEnumAreWrittenAsGiven(): void
    {
        $table = new Table('items');
        $table->primaryKey = ['state'];
        $table->columns['state'] = new Column('state', ColumnType::normalize("ENUM('new', 'Sold')"));

        self::assertStringContainsString("`state` ENUM('new','Sold') NOT NULL", new MysqlSchema($this->database)->create([$table])[0]);
    }

    public function testTextsAreComparedExactly(): void
    {
        $this->database->createTables([self::FIXTURES]);
        foreach (['Ada', 'ada', 'Àda', 'ada ', '10%', '0'] as $i => $title) {
            $this->database->insert(new Book("i$i", $title, new \DateTimeImmutable(), note: $title));
        }
        $books = $this->database->from(Book::class);
        $count = static fn (string $text): array => [
            $books->where(static fn (Book $b) => $b->title === $text)->count(),
            $books->where(static fn (Book $b) => $b->note === $text)->count(),
            $books->where(static fn (Book $b) => str_starts_with($b->title, $text))->count(),
            $books->where(static fn (Book $b) => \in_array($b->title, [$text, 'x'], true))->count(),
        ];
        self::assertSame([[1, 1, 1, 1], [1, 1, 2, 1], [1, 1, 1, 1], [1, 1, 1, 1], [0, 0, 1, 0]], array_map($count, ['Ada', 'ada', 'ada ', '10%', '1']));
        self::assertCount(6, $books->select(static fn (Book $b) => $b->note)->distinct()->toList());
        self::assertCount(6, $books->groupBy(static fn (Book $b) => $b->title, static fn (string $title, array $rows) => [$title, \count($rows)])->toList());
        self::assertSame(['0', '10%', 'Ada', 'ada', 'ada ', 'Àda'], $books->orderBy(static fn (Book $b) => $b->title)
            ->select(static fn (Book $b) => $b->title)->toList());

        $zero = 0; // for MySQL alone, 0 equals every text that is not a number
        self::assertSame(1, $books->where(static fn (Book $b) => $b->title == $zero)->count());
        self::assertSame(1, $books->where(static fn (Book $b) => 0 == $b->title)->count());
        self::assertSame(1, $books->where(static fn (Book $b) => strtolower($b->title) == $zero)->count());
        self::assertSame(1, $books->where(static fn (Book $b) => \in_array($b->title, [$zero], false))->count());

        $this->database->insert(new Shelf('a', place: 'Élysée'));
        self::assertSame(1, $this->database->from(Shelf::class)->where(static fn (Shelf $s) => 'elysee' === $s->place)->count(), 'the collation of the column is kept');

        $this->expectExceptionMessage('Data too long');
        $this->database->insert(new Book(str_repeat('9', 21), 'too long', new \DateTimeImmutable()));
    }

    public function testANumberIsNotComparedWithAnotherText(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $this->database->insert($shelf = new Shelf('a'), new Book('1', 'a', new \DateTimeImmutable(), $shelf));
        $shelves = $this->database->from(Shelf::class);
        $books = $this->database->from(Book::class);
        foreach ([
            static fn (mixed $id) => $shelves->where(static fn (Shelf $s) => $s->id == $id),
            static fn (mixed $id) => $shelves->where(static fn (Shelf $s) => \in_array($s->id, [$id], false)),
            static fn (mixed $id) => $books->where(static fn (Book $b) => $b->shelf == $id),
        ] as $query) {
            self::assertSame(1, $query((string) $shelf->id)->count());
            try {
                $query($shelf->id.'abc')->count(); // the number before the letters, for MySQL alone
                self::fail('a text that is not a number is refused');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("A number is expected, \"{$shelf->id}abc\" given", $e->getMessage());
            }
        }
    }

    public function testDatesAreInUtc(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->database->createTables([self::FIXTURES]);
            $this->database->insert($book = new Book('1', 'a', new \DateTimeImmutable('2026-07-01 00:30:00.25')), new Book('2', 'b', new \DateTimeImmutable('2026-12-16 23:45:00')));
            self::assertSame([['2026-07-01', '2026-07-01 00:30:00.250000', '2026-06-30 22:30:00.250000'], ['2026-12-16', '2026-12-16 23:45:00.000000', '2026-12-16 22:45:00.000000']], $this->database->fetchAll('SELECT day, opens_at, sold_at FROM my_books ORDER BY id', []));

            $books = $this->database->from(Book::class)->orderBy(static fn (Book $b) => $b->id);
            $loaded = $books->first() ?? self::fail();
            self::assertEquals([$book->soldAt, $book->opensAt], [$loaded->soldAt, $loaded->opensAt]);
            self::assertSame(['2026-07-01 00:30 Europe/Paris', true], [$loaded->soldAt->format('Y-m-d H:i e'), abs($loaded->createdAt->getTimestamp() - time()) < 60]);
            self::assertSame(0, $this->database->track($loaded)->save());
            self::assertSame(['2026-07 3 am 250', '2026-12 3 pm 000'], $books->select(static fn (Book $b) => $b->soldAt->format('Y-m N a v'))->toList());
            self::assertEquals([$book->soldAt], $books->take(1)->select(static fn (Book $b) => $b->soldAt)->toList());
            self::assertEquals($book->soldAt, $books->min(static fn (Book $b) => $b->soldAt));
            $groups = $this->database->from(Book::class)->groupBy(static fn (Book $b) => $b->soldAt, static fn (\DateTimeImmutable $at, array $rows) => [$at, \count($rows)]);
            self::assertEquals([[$book->soldAt, 1]], $groups->take(1)->toList());
            $date = new \DateTimeImmutable('2026-06-30T22:30:00.25Z');
            self::assertSame(1, $books->where(static fn (Book $b) => $b->soldAt == $date)->count());
            self::assertSame(1, $books->where(static fn (Book $b) => $b->soldAt->modify('+1 month 2 days') > new \DateTimeImmutable('2026-10-01'))->count());
            self::assertSame(2, $books->where(static fn (Book $b) => $b->opensAt == $b->soldAt)->count());
            self::assertSame(2, $books->where(static fn (Book $b) => $b->day < $b->soldAt)->count());

            $this->database->from(Book::class)->update(static fn (Book $b) => ['opensAt' => $b->soldAt->modify('+1 hour'), 'soldAt' => $b->opensAt]);
            self::assertSame([['2026-07-01 01:30:00.250000', '2026-06-30 22:30:00.250000'], ['2026-12-17 00:45:00.000000', '2026-12-16 22:45:00.000000']], $this->database->fetchAll('SELECT opens_at, sold_at FROM my_books ORDER BY id', []));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testAnUpdateReadsThePreviousValues(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $this->database->insert($book = new Book('1', 'a', new \DateTimeImmutable(), stock: 7, sold: 2), new Book('2', 'b', new \DateTimeImmutable(), stock: 1, sold: 1));
        $one = 1;
        $books = $this->database->from(Book::class);
        self::assertSame(1, $books->where(static fn (Book $b) => '1' === $b->isbn)->update(static fn (Book $b) => ['stock' => $b->sold, 'sold' => $b->stock + $one]));
        self::assertSame([[2, 8], [1, 1]], $this->database->fetchAll('SELECT stock, sold FROM my_books ORDER BY id', []));

        // the columns are assigned in another order, instead of reading the table twice
        $log = new StatementLog();
        $logged = new Database(self::database(seeded: false)->pdo, static::cacheDir(), logger: $log);
        self::assertSame(1, $logged->from(Book::class)->where(static fn (Book $b) => 'b' === $b->title)->update(static fn (Book $b) => ['stock' => 5, 'sold' => $b->stock, 'price' => $b->sold + $one]));
        self::assertSame([[5, 1, '2.00']], $this->database->fetchAll("SELECT stock, sold, price FROM my_books WHERE title = 'b'", []));
        self::assertStringStartsWith('UPDATE "my_books" AS t0 SET "price" = ', $log->statements[0]);
        $this->database->pdo->exec("UPDATE my_books SET stock = 1 WHERE title = 'b'");

        // a condition on the same table
        $max = 2;
        self::assertSame(1, $books->orderByDescending(static fn (Book $b) => $b->id)->take(1)->update(static fn (Book $b) => ['stock' => 40]));
        self::assertSame(1, $books->where(fn (Book $b) => $this->database->from(Book::class)->any(static fn (Book $o) => $o->id < $b->id && $o->stock === $max))->delete());
        self::assertSame([[$book->id]], $this->database->fetchAll('SELECT id FROM my_books', []));
    }

    public function testTheKeysOfAStatementFollowTheFirstOne(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $shelves = array_map(static fn (int $i) => new Shelf("shelf $i"), range(1, 300));
        $this->database->insert(...$shelves, ...[$low = new Shelf('low', $shelves[0]), $tenth = new Shelf('b', $low)]);
        foreach ([$shelves[0], $shelves[157], $shelves[299], $low, $tenth] as $shelf) {
            self::assertSame([[$shelf->name]], $this->database->fetchAll('SELECT name FROM my_shelves WHERE id = ?', [$shelf->id]));
        }

        $this->database->insert($book = new Book('a', 't', new \DateTimeImmutable(), $low));
        self::assertSame('A', $book->label, 'the computed value is read after the insertion');
        $book->isbn = 'bc';
        $this->database->update($book);
        self::assertSame('BC', $book->label);
        self::assertSame(0, $this->database->from(Book::class)->where(static fn (Book $b) => 'missing' === $b->isbn)->update(static fn (Book $b) => ['stock' => 1]));
        self::assertSame(1, $this->database->from(Book::class)->update(static fn (Book $b) => ['title' => $b->title]), 'the rows that match are counted, also when nothing changes');
    }

    public function testAKeyThatIsNotNumbered(): void
    {
        $this->database->createTables([__DIR__.'/Fixtures/MysqlKey']);
        if (self::isMariadb()) {
            $this->database->insert($ticket = new Ticket('a'), $other = new Ticket('b'));
            self::assertSame([[$ticket->code, 'a']], $this->database->fetchAll("SELECT code, title FROM my_tickets WHERE title = 'a'", []));
            self::assertNotSame($ticket->code, $other->code);

            return;
        }
        try {
            $this->database->insert(new Ticket('a'));
            self::fail('its key cannot be read back');
        } catch (\LogicException $e) {
            self::assertStringContainsString('MySQL only tells the keys that it numbers', $e->getMessage());
        }
        self::assertSame([[0]], $this->database->fetchAll('SELECT COUNT(*) FROM my_tickets', []), 'nothing is inserted');
    }

    public function testAnIndexOnAnExpression(): void
    {
        if (self::isMariadb()) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('MariaDB has no index on an expression, such as "lower(title), stock"');
        }
        $this->generateAndRun('1', __DIR__.'/Fixtures/MysqlIndex');
        self::assertSame([], $this->migrations(__DIR__.'/Fixtures/MysqlIndex')->check());
        self::assertSame([[1]], $this->database->fetchAll("SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'my_articles' AND INDEX_NAME LIKE 'my_articles_lower_title_stock_%'", []));
    }

    public function testAnEntityChangedByAnotherTransactionIsStale(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $this->database->insert(new Shelf('before'));
        $other = self::database(seeded: false);
        try {
            $this->database->transaction(static function (Database $db) use ($other): void {
                $mine = $db->from(Shelf::class)->first() ?? self::fail(); // the transaction now sees the rows as they are
                $theirs = $other->from(Shelf::class)->first() ?? self::fail();
                $theirs->name = 'theirs';
                $other->update($theirs);
                $mine->name = 'mine';
                $db->update($mine);
            });
            self::fail('the second change would hide the first one');
        } catch (StaleEntityException) {
        }
        self::assertSame(['theirs'], $this->database->from(Shelf::class)->select(static fn (Shelf $s) => $s->name)->toList());
    }

    public function testNothingIsSavedAloneAfterADeadlock(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $this->database->pdo->exec("CREATE PROCEDURE deadlock() BEGIN ROLLBACK; SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'Deadlock found'; END");
        foreach ([false, true] as $isNested) {
            try {
                $this->database->transaction(static function (Database $db) use ($isNested): void {
                    $db->insert(new Shelf('before'));
                    try {
                        $isNested ? $db->transaction(static fn (Database $db) => $db->call('deadlock')) : $db->call('deadlock');
                    } catch (\PDOException $e) {
                        self::assertInstanceOf(TransactionCancelledException::class, $e);
                        self::assertSame('40001', $e->getCode());
                    }
                    $isNested || $db->insert(new Shelf('after'));
                });
                self::fail('the transaction was cancelled');
            } catch (\PDOException $e) {
                self::assertStringContainsString('run it again from its beginning', $e->getMessage());
            }
            self::assertSame(0, $this->database->from(Shelf::class)->count());
        }
        $this->database->transaction(static fn (Database $db) => $db->insert(new Shelf('again')));
        self::assertSame(1, $this->database->from(Shelf::class)->count());

        $this->expectException(TransactionCancelledException::class);
        $this->database->call('deadlock'); // the same exception outside of a transaction
    }

    public function testJsonIsComparedByValue(): void
    {
        $this->database->createTables([self::FIXTURES]);
        $this->database->insert(new Book('1', 'a', new \DateTimeImmutable(), price: 0.1 + 0.2, tags: ['zeta' => 'Red', 'a' => [2.0]]), new Book('2', 'b', new \DateTimeImmutable(), price: 2.25));
        $books = $this->database->from(Book::class);
        $tags = ['a' => [2.0], 'zeta' => 'Red'];
        self::assertSame(1, $books->where(static fn (Book $b) => $b->tags == $tags)->count());
        self::assertSame(1, $books->where(static fn (Book $b) => $b->tags != $tags)->count());
        self::assertSame(1, $books->where(static fn (Book $b) => 'Red' === Book::tag($b->tags, 'zeta'))->count());
        self::assertSame(0, $books->where(static fn (Book $b) => 'red' === Book::tag($b->tags, 'zeta'))->count());
        self::assertSame([0.3, 2.25], $books->orderBy(static fn (Book $b) => $b->id)->select(static fn (Book $b) => $b->price)->toList());
        self::assertEqualsWithDelta(1.275, $books->average(static fn (Book $b) => $b->price), 1e-9);
        self::assertSame(166.66666666666666, $this->averageOf([100, 200, 200]));
    }

    /** @param list<int> $stocks */
    private function averageOf(array $stocks): ?float
    {
        $this->database->from(Book::class)->delete();
        $this->database->insert(...array_map(static fn (int $i, int $stock) => new Book("s$i", 'a', new \DateTimeImmutable(), stock: $stock), array_keys($stocks), $stocks));

        return $this->database->from(Book::class)->average(static fn (Book $b) => $b->stock);
    }

    public function testAnExistingTableIsAdopted(): void
    {
        $this->database->pdo->exec(<<<'SQL'
            CREATE TABLE my_shelves (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(180) NOT NULL COMMENT 'shown', above_id INT NULL, FOREIGN KEY (above_id) REFERENCES my_shelves (id)) COLLATE utf8mb4_unicode_ci
            SQL);
        self::assertSame([
            self::sql("ALTER TABLE `my_shelves` MODIFY COLUMN `name` VARCHAR(180) COLLATE utf8mb4_0900_bin NOT NULL COMMENT 'shown';"),
        ], array_values(array_filter($this->migrations()->check(), static fn (string $sql) => str_contains($sql, '`my_shelves` M'))), 'INT is enough for an int');
        $this->generateAndRun('1');
        self::assertSame([], $this->migrations()->check());
        self::assertSame([['int']], $this->database->fetchAll("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'my_books' AND COLUMN_NAME = 'shelf_id'", []), 'both sides of a foreign key have the same type');
        $this->database->insert(new Book('1', 'a', new \DateTimeImmutable(), $shelf = new Shelf('s')), $shelf);
    }

    public function testEveryKindOfChange(): void
    {
        foreach ([['Before', 'After'], ['SeveralBefore', 'SeveralAfter']] as [$before, $after]) {
            $this->generateAndRun($before, __DIR__.'/Fixtures/Schema/'.$before);
            $this->generateAndRun($after, __DIR__.'/Fixtures/Schema/'.$after);
            self::assertSame([], $this->migrations(__DIR__.'/Fixtures/Schema/'.$after)->check());
        }
        $sql = (string) file_get_contents((glob($this->directory.'/*_after.sql') ?: [''])[0]);
        self::assertStringContainsString('-- Renamed? Run this instead of adding `name`: ALTER TABLE `products` RENAME COLUMN `title` TO `name`;', $sql);
        self::assertStringContainsString(self::sql("-- Fails if a row has no value: UPDATE `products` first.\nALTER TABLE `products` MODIFY COLUMN `note` LONGTEXT COLLATE utf8mb4_0900_bin NOT NULL;"), $sql);
        self::assertStringContainsString((self::isMariadb() ? '-- MariaDB' : '-- MySQL').' writes an empty value in the rows of `products`', $sql);
    }

    public function testWhatMayLoseDataIsLeftToTheDeveloper(): void
    {
        // another primary key, a type that cannot hold every value, and a computed column
        $this->database->pdo->exec(self::sql('CREATE TABLE my_books (id BIGINT NOT NULL, label VARCHAR(20), day DATETIME NOT NULL, opens_at DATETIME(6) NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), isbn VARCHAR(20) PRIMARY KEY, title VARCHAR(255) NOT NULL, sold_at TIMESTAMP NOT NULL, shelf_id VARCHAR(9), note TEXT NOT NULL, price DECIMAL(10, 2) NOT NULL DEFAULT 9.50, tags JSON NOT NULL, open TINYINT(1) NOT NULL DEFAULT 1, stock INT UNSIGNED NOT NULL, sold BIGINT NOT NULL) COLLATE utf8mb4_0900_bin'));
        self::assertSame(array_map(self::sql(...), [
            "-- `my_books`.`label` changes whether it is computed: this loses its current values.\n-- ALTER TABLE `my_books` DROP COLUMN `label`, ADD COLUMN `label` VARCHAR(20) COLLATE utf8mb4_0900_bin GENERATED ALWAYS AS (upper(isbn)) STORED NULL;",
            "-- `my_books`.`day` is a DATETIME: check that its values can be converted.\n-- ALTER TABLE `my_books` MODIFY COLUMN `day` DATE NOT NULL;",
            "-- `my_books`.`shelf_id` is a VARCHAR(9): check that its values can be converted.\n-- ALTER TABLE `my_books` MODIFY COLUMN `shelf_id` BIGINT NULL;",
            "ALTER TABLE `my_books` MODIFY COLUMN `note` TEXT COLLATE utf8mb4_0900_bin NOT NULL DEFAULT ('it\\'s new');",
            "-- The primary key of `my_books` was (`isbn`): drop the foreign keys that refer to it first.\n-- ALTER TABLE `my_books` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`);",
        ]), array_values(array_filter($this->migrations()->check(), static fn (string $sql) => 1 === preg_match('/MODIFY|computed|PRIMARY KEY, /', $sql) && !str_contains($sql, '`id` BIGINT'))));
    }

    public function testARenamedEntityKeepsItsRows(): void
    {
        $before = __DIR__.'/Fixtures/Schema/Before';
        $renamed = __DIR__.'/Fixtures/Schema/Renamed';
        $this->generateAndRun('before', $before);
        $this->database->pdo->exec("INSERT INTO products (title, sku, stock) VALUES ('Lamp', 'L1', 3)");
        $path = $this->migrations($renamed)->generate('rename') ?? self::fail();
        self::assertStringEndsWith(<<<'SQL'
            -- No entity uses the table `products`.
            -- Renamed? Run this instead of creating `items` and its indexes: ALTER TABLE `products` RENAME TO `items`;
            -- Removed? This loses its data: DROP TABLE `products`;

            SQL, (string) file_get_contents($path));
        file_put_contents($path, 'ALTER TABLE `products` RENAME TO `items`;');
        $this->migrations($renamed)->run();
        self::assertStringContainsString('ALTER TABLE `items` ADD COLUMN `weight` BIGINT NULL;', $this->generateAndRun('weight', $renamed));
        self::assertSame([], $this->migrations($renamed)->check());
        self::assertSame([['Lamp']], $this->database->fetchAll('SELECT title FROM items', []));

        // an index that no entity declares any more, and a column to ignore
        $this->database->pdo->exec('CREATE INDEX slow ON items (note(10))');
        $this->database->pdo->exec('ALTER TABLE items ADD COLUMN other INT');
        $migrations = new Migrations($this->database, $this->directory, [$renamed], ignoredColumns: ['items.other']);
        self::assertSame([], $migrations->check());
        self::assertNull($migrations->generate('nothing'));
    }

    public function testAMigrationContinuesWhereItFailed(): void
    {
        $path = $this->directory.'/1_old.sql';
        file_put_contents($path, "-- a comment; with a semicolon\nCREATE TABLE old (id INT PRIMARY KEY);\nINSERT INTO old VALUES (1); SELECT * FROM old;\nINSERT INTO nowhere VALUES (1);\nINSERT INTO old VALUES (2);\n");
        $migrations = $this->migrations();
        try {
            $migrations->run();
            self::fail('a table is missing');
        } catch (MigrationException $e) {
            self::assertStringContainsString('The migration 1_old failed at its statement 4 of 5', $e->getMessage());
            self::assertStringContainsString('fix the file from this statement, then run it again', $e->getMessage());
        }
        self::assertSame(['1_old' => 'failed'], $migrations->status());
        self::assertSame([[1]], $this->database->fetchAll('SELECT id FROM old', []));

        $sql = (string) file_get_contents($path);
        file_put_contents($path, str_replace('(id INT', '(id BIGINT', $sql));
        try {
            $migrations->run();
            self::fail('what was run cannot change');
        } catch (MigrationException $e) {
            self::assertStringContainsString('failed after 3 statement(s), which the database kept', $e->getMessage());
        }
        file_put_contents($path, str_replace('nowhere VALUES (1)', 'old VALUES (3)', $sql));
        self::assertSame(['1_old'], $migrations->run());
        self::assertSame([[1], [2], [3]], $this->database->fetchAll('SELECT id FROM old ORDER BY id', []));
        self::assertSame(['1_old' => 'run'], $migrations->status());
        self::assertSame([], $migrations->run());
    }

    public function testTriggersFunctionsAndProcedures(): void
    {
        $line = \dirname(__DIR__).'/tests/Fixtures/MysqlCode';
        file_put_contents($this->directory.'/code/set_total.sql', "-- in cents\nSET NEW.total = NEW.unit_price * NEW.quantity;\n");
        file_put_contents($this->directory.'/code/initials.sql', "CREATE OR REPLACE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC\nBEGIN\n    DECLARE n INT DEFAULT 2;\n    RETURN UPPER(LEFT(name, n));\nEND;\n");
        file_put_contents($this->directory.'/code/raise.sql', "CREATE PROCEDURE raise_prices(IN percent INT, INOUT changed INT, OUT highest INT)\nBEGIN\n    UPDATE order_lines SET unit_price = unit_price + unit_price * percent DIV 100;\n    SET changed = changed + ROW_COUNT();\n    SELECT MAX(unit_price) INTO highest FROM order_lines;\n    SELECT 'a result that nobody reads';\n    IF percent < 0 THEN\n        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a price increases';\n    END IF;\n    again:LOOP\n        LEAVE again;\n    END LOOP;\nEND\n");
        $sql = $this->generateAndRun('code', $line);
        self::assertStringContainsString("DROP FUNCTION IF EXISTS `initials`;\n\nDELIMITER //\nCREATE FUNCTION initials(name TEXT)", $sql);
        self::assertStringContainsString("CREATE TRIGGER `order_lines_set_total_update` BEFORE UPDATE ON `order_lines` FOR EACH ROW\nSET NEW.total = NEW.unit_price * NEW.quantity //", $sql);
        self::assertSame([], $this->migrations($line)->check());

        $class = 'Eyrie\Tests\Fixtures\MysqlCode\Line';
        $this->database->insert($one = new $class(100, 3), $two = new $class(250, 1));
        self::assertSame([300, 250], [$one->total, $two->total], 'what the trigger computes is read back');
        $one->quantity = 5;
        $this->database->update($one);
        self::assertSame(500, $one->total);

        self::assertSame(['changed' => 3, 'highest' => 275], $this->database->call('raise_prices', 10, 1));
        self::assertSame(['changed' => 2, 'highest' => 275], $this->database->call('raise_prices', changed: 0, percent: 0));
        self::assertSame([['AD']], $this->database->fetchAll('SELECT initials(?)', ['ada']));
        foreach ([[[], 'needs a value for "percent"'], [[1, 2, 3], 'has no parameter for argument 3'], [['changed' => 1], 'needs a value for "percent"'], [['percent' => 1, 'changed' => 0, 'unknown' => 2], 'has no parameter for "unknown"']] as [$arguments, $message]) {
            try {
                $this->database->call('raise_prices', ...$arguments);
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        try {
            $this->database->call('raise_prices', -1, 0);
            self::fail('the procedure fails after its first result');
        } catch (\PDOException $e) {
            self::assertStringContainsString('a price increases', $e->getMessage());
        }

        // only what changed is migrated
        file_put_contents($this->directory.'/code/set_total.sql', 'SET NEW.total = NEW.unit_price * NEW.quantity + 1');
        unlink($this->directory.'/code/initials.sql');
        $sql = $this->generateAndRun('changed', $line);
        self::assertStringNotContainsString('raise_prices', $sql);
        self::assertSame(2, substr_count($sql, "\nCREATE TRIGGER"));
        self::assertStringContainsString("-- No file defines the function `initials`.\n-- Removed? DROP FUNCTION `initials`;", $sql);
        $this->database->insert($three = new $class(1, 1));
        self::assertSame(2, $three->total);
    }

    /** The SQL of MySQL as MariaDB writes it. */
    private static function sql(string $sql): string
    {
        return self::isMariadb() ? strtr($sql, ['utf8mb4_0900_bin' => 'utf8mb4_nopad_bin', ' STORED NULL' => ' STORED', "DEFAULT ('it\\'s new')" => "DEFAULT 'it\\'s new'"]) : $sql;
    }

    /** @return iterable<string, array{\Closure(self): mixed, string}> */
    public static function refused(): iterable
    {
        yield 'function returning rows' => [static fn (self $test) => $test->database->from(Book::class, function: 'near'), 'from(function: ...) needs PostgreSQL'];
        yield 'partial index' => [static fn (self $test) => $test->database->createTables([__DIR__.'/Fixtures/Lite']), 'has the option "where", which '.(self::isMariadb() ? 'MariaDB' : 'MySQL').' does not have'];
        yield 'tables in a transaction' => [static fn (self $test) => $test->database->transaction(static fn (Database $db) => $db->createTables([self::FIXTURES])), 'createTables() cannot run in a transaction'];
        yield 'a body without a trigger' => [static function (self $test): void {
            file_put_contents($test->directory.'/code/x.sql', 'SET NEW.a = 1');
            $test->migrations()->check();
        }, 'is not the body of a trigger'];
        yield 'a trigger without its body' => [static fn (self $test) => $test->migrations(__DIR__.'/Fixtures/MysqlCode')->check(), 'needs its body in a file set_total.sql'];
        yield 'another character set' => [static fn (self $test) => new Mysql()->connect(new \PDO(str_replace('utf8mb4', 'gbk', (string) getenv('DB_DSN')), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')), opened: true), 'add charset=utf8mb4 to the DSN'];
        yield 'an old MariaDB' => [static fn (self $test) => new Mariadb()->connect(self::server('5.5.5-10.6.20-MariaDB-log'), opened: true), 'Eyrie needs MariaDB 10.11 or later, this one is 10.6.20'];
        yield 'the driver of the other one' => [static fn (self $test) => new Database(static fn () => self::database(seeded: false)->pdo, static::cacheDir(), driver: self::isMariadb() ? 'mysql' : 'mariadb')->pdo, 'give it to the constructor'];
        yield 'an old server' => [static fn (self $test) => new Mysql()->connect(self::server('8.0.40'), opened: true), 'Eyrie needs MySQL 8.4 or later'];
    }

    /** @param \Closure(self): mixed $work */
    #[DataProvider('refused')]
    public function testWhatMysqlLacksIsRefused(\Closure $work, string $message): void
    {
        $this->expectExceptionMessage($message);
        $work($this);
    }

    private static function server(string $version): \PDO
    {
        return new class($version) extends \PDO {
            public function __construct(private string $version)
            {
                parent::__construct('sqlite::memory:');
            }

            public function getAttribute(int $attribute): mixed
            {
                return $this->version;
            }
        };
    }

    private function migrations(string $path = self::FIXTURES): Migrations
    {
        return new Migrations($this->database, $this->directory, [$path], functions: $this->directory.'/code');
    }

    private function generateAndRun(string $name, string $path = self::FIXTURES): string
    {
        $file = $this->migrations($path)->generate($name) ?? self::fail('the tables change');
        $this->migrations($path)->run();

        return (string) file_get_contents($file);
    }
}
