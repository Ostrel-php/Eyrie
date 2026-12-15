<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Tests\Fixtures\WarmedQueries;

final class WarmerTest extends TestCase
{
    public function testWarmedClosuresAreReadFromTheCache(): void
    {
        $result = self::db()->warm([__DIR__.'/Fixtures/WarmedQueries.php']);
        self::assertSame(['compiled' => 7, 'errors' => []], $result, 'two closures in adults(), one in emails(), four in ordersByUser(), none in notAQuery()');

        // next process, in production: everything comes from the files written by the warmer
        $db = new Database(new \PDO('sqlite::memory:'), static::cacheDir(), autoReload: false);
        $queries = new WarmedQueries($db);
        $queries->adults(18);
        $queries->emails();
        $queries->ordersByUser();
        self::assertSame(['memory' => 0, 'file' => 7, 'compiled' => 0], $db->compiler->stats);
    }

    public function testUntranslatableClosuresAreReported(): void
    {
        $result = self::db()->warm([__DIR__.'/Fixtures/Untranslatable']);

        self::assertSame(0, $result['compiled']);
        self::assertCount(1, $result['errors']);
        self::assertMatchesRegularExpression('/Expression cannot be translated to SQL: `\$u->fullName\(\)` \(.*BrokenQuery\.php:\d+\)/', $result['errors'][0]);
    }
}
