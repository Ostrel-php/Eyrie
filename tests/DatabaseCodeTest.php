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
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\Fixtures\Code\Before\Line;

/** Functions, procedures, triggers and computed columns, each test in its own PostgreSQL schema. */
final class DatabaseCodeTest extends TestCase
{
    private const string BEFORE = __DIR__.'/Fixtures/Code/Before';
    private const string AFTER = __DIR__.'/Fixtures/Code/After';

    private const string TOTAL = <<<'SQL'
        CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            NEW.total := NEW.price * NEW.quantity;
            RETURN NEW;
        END $$;
        SQL;

    private const string LOG = <<<'SQL'
        CREATE OR REPLACE FUNCTION log_line() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            CREATE TABLE IF NOT EXISTS log (label TEXT);
            INSERT INTO log VALUES (NEW.label);
            RETURN NULL;
        END $$
        SQL;

    private Database $database;
    private string $directory;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->directory = sys_get_temp_dir().'/eyrie-code-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/functions', recursive: true);
        mkdir($this->directory.'/migrations');
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
        $this->database->pdo->exec('DROP SCHEMA IF EXISTS code CASCADE; CREATE SCHEMA code; SET search_path TO code');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->exec('DROP SCHEMA code CASCADE');
            array_map(unlink(...), [...glob($this->directory.'/*/*') ?: []]);
            array_map(rmdir(...), [...glob($this->directory.'/*') ?: [], $this->directory]);
        }
    }

    public function testTablesThenFunctionsThenTriggersAreCreated(): void
    {
        $this->install();
        $sql = $this->migration('before');

        self::assertStringContainsString('"total" BIGINT NOT NULL,', $sql);
        self::assertStringContainsString('"code" TEXT NOT NULL GENERATED ALWAYS AS (upper( label )) STORED', $sql);
        self::assertStringContainsString(self::TOTAL, $sql);
        self::assertStringEndsWith(<<<'SQL'
            CREATE OR REPLACE TRIGGER "set_line_total" BEFORE INSERT OR UPDATE ON "lines"
                FOR EACH ROW EXECUTE FUNCTION set_line_total();

            CREATE OR REPLACE TRIGGER "lines_log" AFTER INSERT ON "lines"
                FOR EACH ROW EXECUTE FUNCTION log_line();

            SQL, $sql);
        self::assertSame([], $this->migrations(self::BEFORE)->check());
        self::assertNull($this->migrations(self::BEFORE)->generate(), 'PostgreSQL describes the code as the files do');
    }

    public function testComputedValuesAreReadBack(): void
    {
        $this->install();
        $lines = [new Line('lamp', 10, 3), new Line('desk', 50, 1)];
        $this->database->insert(...$lines);
        self::assertSame([[30, 'LAMP'], [50, 'DESK']], array_map(static fn (Line $l) => [$l->total, $l->code], $lines));

        $lines[0]->quantity = 4;
        $this->database->update($lines[0]);
        self::assertSame(40, $lines[0]->total);

        $changes = $this->database->track($lines[1]);
        $lines[1]->label = 'table';
        self::assertSame(1, $changes->save());
        self::assertSame('TABLE', $lines[1]->code);
        self::assertSame(0, $changes->save(), 'a value of the database is not a change');
        self::assertSame([['lamp'], ['desk']], $this->database->fetchAll('SELECT label FROM log ORDER BY ctid', []));

        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage('$total: it is computed by the database');
        $this->database->from(Line::class)->update(static fn (Line $l) => ['total' => 0]);
    }

    public function testOnlyWhatChangedIsMigrated(): void
    {
        $this->install();
        $changed = str_replace('NEW.price * NEW.quantity', 'NEW.price * NEW.quantity * 2', self::TOTAL);
        $this->write('set_line_total', $changed);

        self::assertSame([$changed], $this->migrations(self::BEFORE)->check());
        self::assertStringEndsWith("running it.\n\n$changed\n", $this->generate(self::BEFORE, 'body'));
        $this->migrations(self::BEFORE)->run();
        $line = new Line('lamp', 10, 3);
        $this->database->insert($line);
        self::assertSame(60, $line->total);
    }

    public function testAChangedEntityChangesItsTriggersAndExpressions(): void
    {
        $this->install();
        unlink($this->directory.'/functions/log_line.sql');
        $sql = $this->generate(self::AFTER, 'after');

        self::assertStringEndsWith(<<<'SQL'
            ALTER TABLE "lines" DROP COLUMN "code";
            ALTER TABLE "lines" ADD COLUMN "code" TEXT NOT NULL GENERATED ALWAYS AS (lower(label)) STORED;

            CREATE OR REPLACE TRIGGER "set_line_total" BEFORE INSERT OR UPDATE ON "lines"
                FOR EACH ROW WHEN (NEW.quantity > 0) EXECUTE FUNCTION set_line_total();

            -- No entity declares the trigger lines_log ON lines.
            -- Removed? DROP TRIGGER lines_log ON lines;

            -- No file defines the function log_line().
            -- Removed? DROP FUNCTION log_line();

            SQL, $sql);
        $this->migrations(self::AFTER)->run();
        self::assertSame([], $this->migrations(self::AFTER)->check());

        $ignoring = new Migrations($this->database, $this->directory.'/migrations', [self::AFTER], functions: $this->directory.'/functions', ignoredFunctions: ['*log*']);
        self::assertNull($ignoring->generate());
    }

    public function testFilesAreRunInTheOrderTheyNeed(): void
    {
        $this->write('a_uses_b', 'CREATE FUNCTION quadruple(i INT) RETURNS INT LANGUAGE sql IMMUTABLE AS $$ SELECT double(double(i)) $$');
        $this->write('b', 'CREATE FUNCTION double(i INT) RETURNS INT LANGUAGE sql IMMUTABLE AS $$ SELECT i * 2 $$');
        $this->install();
        $sql = $this->migration('before');

        self::assertLessThan(strpos($sql, 'FUNCTION quadruple'), strpos($sql, 'FUNCTION double'));
        self::assertSame([[12]], $this->database->fetchAll('SELECT quadruple(3)', []));
    }

    public function testAFunctionWhoseReturnTypeChangesIsDropped(): void
    {
        $this->write('double', 'CREATE OR REPLACE FUNCTION double(i INT) RETURNS INT LANGUAGE sql AS $$ SELECT i * 2 $$');
        $this->install();
        $this->write('double', $changed = 'CREATE OR REPLACE FUNCTION double(i INT) RETURNS BIGINT LANGUAGE sql AS $$ SELECT i * 2::bigint $$');

        self::assertSame(["DROP FUNCTION double(integer);\n$changed;"], $this->migrations(self::BEFORE)->check());
        $this->generate(self::BEFORE, 'type');
        $this->migrations(self::BEFORE)->run();
        self::assertSame([], $this->migrations(self::BEFORE)->check());
    }

    public function testAnInvalidFileIsReported(): void
    {
        $this->write('broken', 'CREATE FUNCTION broken() RETURNS INT LANGUAGE sql AS $$ SELECT missing $$');
        $this->write('set_line_total', self::TOTAL);
        $this->write('log_line', self::LOG);

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessageMatches('~/broken\.sql: .*column "missing" does not exist~s');
        $this->migrations(self::BEFORE)->check();
    }

    public function testATriggerNeedsItsFunction(): void
    {
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessageMatches('/function set_line_total\(\) does not exist/');
        $this->migrations(self::BEFORE)->check();
    }

    public function testNothingRemainsOfTheComparison(): void
    {
        $this->write('set_line_total', self::TOTAL);
        $this->write('log_line', self::LOG);

        self::assertNotSame([], $this->migrations(self::BEFORE)->check());
        self::assertSame([[0, 0]], $this->database->fetchAll("SELECT (SELECT COUNT(*) FROM pg_proc WHERE pronamespace = 'code'::regnamespace), (SELECT COUNT(*) FROM pg_class WHERE relnamespace = 'code'::regnamespace)", []));
    }

    public function testAColumnToCompleteDoesNotHideTheTriggers(): void
    {
        // the table has rows: the new NOT NULL columns are refused until the developer gives them a value
        $this->database->pdo->exec('CREATE TABLE lines (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, label TEXT NOT NULL, price BIGINT NOT NULL, quantity BIGINT NOT NULL)');
        $this->database->pdo->exec("INSERT INTO lines (label, price, quantity) VALUES ('lamp', 1, 1)");
        $this->write('set_line_total', self::TOTAL);
        $this->write('log_line', self::LOG);
        $sql = $this->generate(self::BEFORE, 'complete');

        self::assertStringContainsString('-- Fails if "lines" has rows', $sql);
        self::assertStringContainsString('CREATE OR REPLACE TRIGGER "set_line_total"', $sql);
    }

    private function install(): void
    {
        $this->write('set_line_total', self::TOTAL);
        $this->write('log_line', self::LOG);
        $this->generate(self::BEFORE, 'before');
        $this->migrations(self::BEFORE)->run();
    }

    private function write(string $name, string $sql): void
    {
        file_put_contents("{$this->directory}/functions/$name.sql", $sql."\n");
    }

    private function migrations(string $entities): Migrations
    {
        return new Migrations($this->database, $this->directory.'/migrations', [$entities], functions: $this->directory.'/functions');
    }

    private function generate(string $entities, string $name): string
    {
        return (string) file_get_contents($this->migrations($entities)->generate($name) ?? self::fail('A migration is expected'));
    }

    private function migration(string $name): string
    {
        return (string) file_get_contents((glob("{$this->directory}/migrations/*_$name.sql") ?: [''])[0]);
    }
}
