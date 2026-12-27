<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\QueryLogger;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** The tests of the document mapper: the ones that need MongoDB run on the server of MONGODB_URL. */
#[RequiresPhpExtension('mongodb')]
abstract class DocumentTestCase extends TestCase
{
    protected const string DATABASE = 'eyrie_tests';

    protected static function cacheDir(): string
    {
        return sys_get_temp_dir().'/eyrie-tests-'.getmypid();
    }

    /** A store that is not connected: to read the commands. */
    protected static function store(): DocumentStore
    {
        return new DocumentStore(new Manager('mongodb://nowhere.invalid'), self::DATABASE, self::cacheDir());
    }

    private static function url(): string
    {
        return getenv('MONGODB_URL') ?: self::markTestSkipped('MONGODB_URL missing: run with make test-mongodb');
    }

    private static function manager(): Manager
    {
        $url = self::url(); // first: without a server, the test is skipped even if the extension is missing

        return new Manager($url);
    }

    /** The URL of an application, which names its database. */
    protected static function databaseUrl(): string
    {
        return preg_replace('#^(mongodb://[^/]+)/?#', '$1/'.self::DATABASE, self::url()) ?? '';
    }

    protected static function mongo(?QueryLogger $logger = null): DocumentStore
    {
        return new DocumentStore(self::manager(), self::DATABASE, self::cacheDir(), logger: $logger);
    }

    protected static function emptyDatabase(): void
    {
        self::manager()->executeCommand(self::DATABASE, new Command(['dropDatabase' => 1]));
    }

    /** Faster than a new database, and keeps the indexes. */
    protected static function emptyCollections(string ...$collections): void
    {
        $manager = self::manager();
        foreach ($collections as $collection) {
            $bulk = new BulkWrite();
            $bulk->delete([]);
            $manager->executeBulkWrite(self::DATABASE.'.'.$collection, $bulk);
        }
    }
}
