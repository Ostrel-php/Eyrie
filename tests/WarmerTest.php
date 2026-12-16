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
        $db = new Database(static fn () => throw new \LogicException('not connected'), static::cacheDir(), autoReload: false);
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

    public function testEveryErrorHasItsFileAndLine(): void
    {
        $file = __DIR__.'/Bridge/PhpStan/Fixtures/Queries.php';
        $errors = self::db()->warm([$file])['errors'];

        self::assertContains("App\User::\$orders is a collection: use array_any(), array_all() or count() ($file:49)", $errors);
        self::assertContains("Unknown named parameter \$colunm ($file:67)", $errors, 'a wrong attribute does not stop the others');
    }
}
