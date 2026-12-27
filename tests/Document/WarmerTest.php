<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\Tests\Document\Fixtures\WarmedDocuments;
use MongoDB\Driver\Manager;

final class WarmerTest extends DocumentTestCase
{
    public function testWarmedClosuresAreReadFromTheCache(): void
    {
        $file = __DIR__.'/Fixtures/WarmedDocuments.php';
        self::assertSame(['compiled' => 10, 'errors' => []], self::store()->warm([$file]));

        $store = new DocumentStore(new Manager('mongodb://nowhere.invalid'), 'shop', self::cacheDir(), autoReload: false);
        new WarmedDocuments($store)->commands(3);
        self::assertSame(['memory' => 0, 'file' => 10, 'compiled' => 0], $store->compiler->stats);
    }

    public function testTheEntitiesAreLeftToTheirDatabase(): void
    {
        self::assertSame(['compiled' => 0, 'errors' => []], self::store()->warm([__DIR__.'/../Fixtures/WarmedQueries.php']));
    }
}
