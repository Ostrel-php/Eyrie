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
use Eyrie\Schema\Migrations;
use Eyrie\Schema\Table;
use Eyrie\Tests\Fixtures\Checks\After;
use Eyrie\Tests\Fixtures\Checks\Before;
use Eyrie\Tests\Fixtures\Checks\Computed;
use Eyrie\Tests\Fixtures\Checks\Recomputed;
use Eyrie\Tests\Fixtures\Checks\Unchecked;

/** #[Check] and `comment:` in the migrations of the four databases (ADR 0035). */
final class ChecksAndCommentsTest extends TestCase
{
    private Database $database;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/eyrie-checks-'.bin2hex(random_bytes(4));
        $this->database = self::database(seeded: false);
        if (self::isPostgres()) {
            $this->database->pdo->exec('DROP SCHEMA IF EXISTS checks CASCADE; CREATE SCHEMA checks; SET search_path TO checks');
        }
        $this->drop();
    }

    protected function tearDown(): void
    {
        $this->drop();
        if (self::isPostgres()) {
            $this->database->pdo->exec('DROP SCHEMA checks CASCADE');
        }
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        @rmdir($this->directory);
        unset($this->database);
    }

    public function testTheDatabaseChecksTheRows(): void
    {
        $this->generateAndRun('Before');
        $this->database->insert(new Before\Item(0));

        self::assertStringContainsString('checked_items_price_0_', $this->refused(new Before\Item(-1)), 'the name tells the rule');
        self::assertStringContainsString('checked_items_label_', $this->refused(new Before\Item(1, '')));
        self::assertNull($this->migrations('Before')->generate(), 'the database has everything');
    }

    public function testTheChecksFollowTheEntity(): void
    {
        $this->generateAndRun('Before');
        $this->database->insert($first = new Before\Item(5, 'kept'));
        $before = $this->migrations('After')->check();
        self::assertStringContainsString('breaks', implode("\n", $before));

        $this->generateAndRun('After');
        self::assertSame([], $this->migrations('After')->check());
        self::assertNull($this->migrations('After')->generate());
        self::assertSame([[$first->id, 'kept']], $this->database->fetchAll('SELECT id, label FROM checked_items', []));

        $this->database->insert(new After\Item(2, ''));
        foreach (['price' => new After\Item(0), 'discount' => new After\Item(5, 'x', 5)] as $rule => $item) {
            self::assertStringContainsString('checked_items_'.$rule, $this->refused($item));
        }
        $gone = new After\Item(1);
        $gone->state = 'sold; gone';
        $this->database->insert($gone);
        $gone->state = 'other';
        self::assertStringContainsString('checked_items_state_in', $this->refused($gone, insert: false));

        $this->database->execute("DELETE FROM checked_items WHERE label = ''", []);
        $this->generateAndRun('Before');
        self::assertSame([], $this->migrations('Before')->check(), 'and back');
    }

    public function testTheChecksWrittenByHandAreKept(): void
    {
        if (self::isSqlite()) {
            self::markTestSkipped('SQLite cannot add a check to a table');
        }
        $this->generateAndRun('Before');
        $this->database->pdo->exec('ALTER TABLE checked_items ADD CONSTRAINT by_hand CHECK (price < 1000)');
        if (self::isMysql()) { // MariaDB keeps it in the definition of the column, which a new comment writes again
            $this->database->pdo->exec("ALTER TABLE checked_items MODIFY COLUMN price BIGINT NOT NULL COMMENT 'In cents' CHECK (price <> 7)");
        }
        $sql = $this->generateAndRun('After');

        self::assertStringNotContainsString('by_hand', $sql);
        self::assertStringContainsString('by_hand', $this->refused(new After\Item(1000)));
        if (self::isMysql()) {
            $this->refused(new After\Item(7));
        }
    }

    public function testAComputedColumnKeepsItsChecksItsIndexAndItsComment(): void
    {
        $this->generateAndRun('Computed');
        $this->database->insert(new Computed\Item(5));
        self::assertStringContainsString('checked_items_label', $this->refused(new Computed\Item(5, 'Å х')), 'no byte of a letter is lost');

        // the check on an ignored column is still written again; MySQL cannot ignore a column that another one is computed from
        $this->generateAndRun('Recomputed', self::isMysql() ? [] : ['checked_items.price']);
        self::assertNull($this->migrations('Recomputed')->generate());
        self::assertSame([[15]], $this->database->fetchAll('SELECT total FROM checked_items', []));
        self::assertStringContainsString('checked_items_total_price', $this->refused(new Recomputed\Item(-1)));
        self::assertStringContainsString('checked_items_total_1000', $this->refused(new Recomputed\Item(500)));
        self::assertSame(self::isSqlite() ? null : 'The total', $this->comment('total'));
        self::assertSame(self::isSqlite() ? null : 'Ångström, хорошо', $this->comment(null));

        $this->generateAndRun('Unchecked');
        self::assertNull($this->migrations('Unchecked')->generate());
        $this->database->insert(new Unchecked\Item(500));
        if (!self::isSqlite()) {
            $this->generateAndRun('Recommented');
            self::assertSame('Without tax', $this->comment('total'));
            self::assertNull($this->migrations('Recommented')->generate());
        }
    }

    public function testTheCheckOfAnIgnoredColumnIsLeft(): void
    {
        $this->generateAndRun('Before');

        self::assertNull($this->migrations('Before', ['checked_items.price'])->generate());
        self::assertStringContainsString('checked_items_price', $this->refused(new Before\Item(-1)));
    }

    public function testACheckHasNoSqlComment(): void
    {
        $table = new Table('items');
        $table->addCheck("label <> '--'");

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('A check of the table "items" has a comment');
        $table->addCheck("price >= 0 -- not negative\n AND price < 10");
    }

    public function testTheTablesOfTheTestsHaveTheChecks(): void
    {
        $this->database->createTables([__DIR__.'/Fixtures/Checks/Before']);

        self::assertStringContainsString('checked_items_price', $this->refused(new Before\Item(-1)));
        self::assertSame(self::isSqlite() ? null : 'In cents', $this->comment());
        self::assertSame([], $this->migrations('Before')->check());
    }

    public function testTheComments(): void
    {
        $this->generateAndRun('Before');
        if (self::isSqlite()) {
            self::assertNull($this->migrations('Before')->generate(), 'it has none, and nothing is asked again');

            return;
        }
        self::assertSame(['In cents', 'What the shop sells', 'The item that it replaces'], [$this->comment(), $this->comment(null), $this->comment('previous_id')]);

        $this->database->pdo->exec(self::isMysql() ? "ALTER TABLE checked_items COMMENT='other'" : "COMMENT ON TABLE checked_items IS 'other'");
        self::assertSame([], $this->migrations('Before')->check(), 'the entities work without it');
        $this->generateAndRun('Before');
        self::assertSame('What the shop sells', $this->comment(null));

        $this->generateAndRun('After');
        self::assertSame(['The shop\'s price, in cents \ euros', 'What the shop sells'], [$this->comment(), $this->comment(null)]);
        self::assertNull($this->migrations('After')->generate());
    }

    /** @param list<string> $ignoredColumns */
    private function migrations(string $version, array $ignoredColumns = []): Migrations
    {
        return new Migrations($this->database, $this->directory, [__DIR__."/Fixtures/Checks/$version"], ignoredColumns: $ignoredColumns);
    }

    /** @param list<string> $ignoredColumns */
    private function generateAndRun(string $version, array $ignoredColumns = []): string
    {
        $path = $this->migrations($version, $ignoredColumns)->generate(bin2hex(random_bytes(4))) ?? self::fail('A migration is expected');
        // two migrations of the same second are run in the order of their names
        $ordered = \sprintf('%s/%02d.sql', $this->directory, \count(glob($this->directory.'/*.sql') ?: []));
        rename($path, $ordered);
        $this->migrations($version)->run();

        return (string) file_get_contents($ordered);
    }

    /** The error of a refused row. */
    private function refused(object $item, bool $insert = true): string
    {
        try {
            $insert ? $this->database->insert($item) : $this->database->update($item);
        } catch (\PDOException $e) {
            return $e->getMessage();
        }
        self::fail('The row was accepted');
    }

    private function comment(?string $column = 'price'): ?string
    {
        if (self::isSqlite()) {
            return null;
        }
        [$sql, $params] = match (true) {
            self::isPostgres() => null === $column ? ["SELECT obj_description('checked_items'::regclass, 'pg_class')", []] : ["SELECT col_description('checked_items'::regclass, attnum) FROM pg_attribute WHERE attrelid = 'checked_items'::regclass AND attname = ?", [$column]],
            null === $column => ["SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checked_items'", []],
            default => ["SELECT COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checked_items' AND COLUMN_NAME = ?", [$column]],
        };
        $comment = $this->database->fetchAll($sql, $params)[0][0] ?? null;

        return null === $comment ? null : (string) $comment;
    }

    private function drop(): void
    {
        $this->database->pdo->exec('DROP TABLE IF EXISTS checked_items');
        $this->database->pdo->exec('DROP TABLE IF EXISTS eyrie_migrations');
    }
}
