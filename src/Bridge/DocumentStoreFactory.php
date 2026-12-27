<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\QueryLogger;
use MongoDB\Driver\Manager;

/**
 * Creates the DocumentStore of an application from a URL that names its database.
 *
 * @internal
 */
final class DocumentStoreFactory
{
    public static function fromUrl(#[\SensitiveParameter] string $url, string $cacheDir, bool $autoReload, ?QueryLogger $logger = null): DocumentStore
    {
        if (1 !== preg_match('#^mongodb(?:\+srv)?://[^/]+/([^/?]+)#', $url, $match)) {
            throw new InvalidArgumentException('The URL of MongoDB must name its database: mongodb://user:password@host:27017/database?replicaSet=rs0');
        }
        if (!\extension_loaded('mongodb')) {
            throw new InvalidArgumentException('The documents need the PHP extension mongodb');
        }

        return new DocumentStore(new Manager($url), rawurldecode($match[1]), $cacheDir, $autoReload, $logger);
    }
}
