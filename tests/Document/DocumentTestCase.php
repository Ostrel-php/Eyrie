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
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** The tests of the document mapper: the ones that need MongoDB run on the server of MONGODB_URL. */
#[RequiresPhpExtension('mongodb')]
abstract class DocumentTestCase extends TestCase
{
    private const string DATABASE = 'eyrie_tests';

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

    protected static function mongo(?QueryLogger $logger = null): DocumentStore
    {
        return new DocumentStore(new Manager(self::url()), self::DATABASE, self::cacheDir(), logger: $logger);
    }

    protected static function emptyDatabase(): void
    {
        new Manager(self::url())->executeCommand(self::DATABASE, new Command(['dropDatabase' => 1]));
    }
}
