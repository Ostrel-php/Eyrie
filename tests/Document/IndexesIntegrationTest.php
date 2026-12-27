<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Bridge\Console\CheckIndexesCommand;
use Eyrie\Bridge\Console\CreateIndexesCommand;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Indexes;
use Eyrie\Exception\MappingException;
use Eyrie\Tests\Document\Fixtures\Indexed\Account;
use MongoDB\Driver\Exception\BulkWriteException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class IndexesIntegrationTest extends DocumentTestCase
{
    private const array ALL = [
        'accounts: an index on created, _id',
        'accounts: an index on lines.sku',
        'accounts: a unique index on team, alias, only where alias exists',
        'accounts: a unique index on email',
        'accounts: a unique index on phone, only where phone exists',
    ];

    private DocumentStore $store;
    private Indexes $indexes;

    protected function setUp(): void
    {
        self::emptyDatabase();
        $this->store = self::mongo();
        $this->indexes = new Indexes($this->store, [__DIR__.'/Fixtures/Indexed']);
    }

    public function testCreatesTheMissingIndexes(): void
    {
        self::assertEqualsCanonicalizing(['missing' => self::ALL, 'different' => [], 'undeclared' => []], $this->indexes->check(), 'the collection does not exist');
        self::assertEqualsCanonicalizing(self::ALL, $this->indexes->create());
        self::assertSame(['missing' => [], 'different' => [], 'undeclared' => []], $this->indexes->check());
        self::assertSame([], $this->indexes->create());
    }

    public function testSeveralDocumentsCanHaveNoValue(): void
    {
        $this->indexes->create();
        $this->store->insert(new Account('ada@example.com'), new Account('alan@example.com'));
        $this->store->insert(new Account('grace@example.com', '555'));
        self::assertSame(3, $this->store->from(Account::class)->count());

        $this->expectException(BulkWriteException::class);
        $this->expectExceptionMessage('index: phone_1');
        $this->store->insert(new Account('edsger@example.com', '555'));
    }

    public function testReportsTheOtherIndexes(): void
    {
        $this->createIndexes(
            ['name' => 'by_email', 'key' => ['email' => 1]],
            ['name' => 'phone_1', 'key' => ['phone' => 1], 'unique' => true],
            ['name' => 'text', 'key' => ['alias' => 'text']],
            ['name' => 'recent', 'key' => ['created' => -1, '_id' => -1]],
            ['name' => 'skus', 'key' => ['lines.sku' => 1.0]],
            ['name' => 'some_skus', 'key' => ['lines.sku' => 1], 'sparse' => true],
        );

        self::assertEquals([
            'missing' => ['accounts: a unique index on team, alias, only where alias exists'],
            'different' => [
                'accounts: by_email must be a unique index on email. Run db.getCollection("accounts").dropIndex("by_email"), then create it again',
                'accounts: phone_1 must be a unique index on phone, only where phone exists. Run db.getCollection("accounts").dropIndex("phone_1"), then create it again',
            ],
            'undeclared' => ['accounts: text', 'accounts: some_skus'],
        ], $this->indexes->check());
    }

    public function testTheCommands(): void
    {
        $check = new CommandTester(new CheckIndexesCommand($this->indexes));
        $create = new CommandTester(new CreateIndexesCommand($this->indexes));

        self::assertSame(Command::FAILURE, $check->execute([]));
        self::assertStringContainsString('5 difference(s) between the database and the documents: run eyrie:indexes:create', self::display($check));
        self::assertSame(Command::SUCCESS, $create->execute([]));
        self::assertStringContainsString('5 index(es) created', self::display($create));
        self::assertSame(Command::SUCCESS, $check->execute([]));

        self::emptyDatabase();
        $this->createIndexes(['name' => 'by_email', 'key' => ['email' => 1]]);
        self::assertSame(Command::FAILURE, $create->execute([]), 'an index is never replaced');
        self::assertStringContainsString('dropIndex("by_email")', self::display($create));
        self::assertSame(Command::FAILURE, $check->execute([]));
    }

    public function testTheCommandsWithoutAFramework(): void
    {
        $directory = self::cacheDir().'/indexes';
        mkdir($directory, recursive: true);
        file_put_contents($directory.'/eyrie.php', \sprintf(<<<'PHP'
            <?php
            $store = new Eyrie\Document\DocumentStore(new MongoDB\Driver\Manager(getenv('MONGODB_URL')), %s, __DIR__.'/cache');

            return [new Eyrie\Document\Indexes($store, [%s])];
            PHP, var_export(self::DATABASE, true), var_export(__DIR__.'/Fixtures/Indexed', true)));
        foreach ([['indexes:check', 1, 'run indexes:create'], ['indexes:create', 0, '5 index(es) created'], ['indexes:check', 0, 'MongoDB has the indexes']] as [$name, $expectedCode, $expected]) {
            $lines = [];
            exec(\sprintf('cd %s && %s %s %s 2>&1', escapeshellarg($directory), escapeshellarg(\PHP_BINARY), escapeshellarg(\dirname(__DIR__, 2).'/bin/eyrie'), $name), $lines, $code);
            self::assertStringContainsString($expected, (string) preg_replace('/\s+/', ' ', implode("\n", $lines)), $name);
            self::assertSame($expectedCode, $code, $name);
        }
        unlink($directory.'/eyrie.php');
        rmdir($directory);
    }

    public function testRefusesTwoDocumentsInACollection(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Two documents are stored in the collection');
        new Indexes($this->store, [__DIR__.'/Fixtures/Indexed', __DIR__.'/Fixtures/SameCollection'])->check();
    }

    /** @param array<string, mixed> ...$indexes */
    private function createIndexes(array ...$indexes): void
    {
        $this->store->connection->command(['createIndexes' => 'accounts', 'indexes' => array_values($indexes)]);
    }

    private static function display(CommandTester $command): string
    {
        return (string) preg_replace('/\s+/', ' ', $command->getDisplay());
    }
}
