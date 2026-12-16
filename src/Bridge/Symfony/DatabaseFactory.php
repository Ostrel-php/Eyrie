<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony;

use Eyrie\Bridge\ConnectionFactory;
use Eyrie\Database;
use Eyrie\QueryLogger;
use Eyrie\Sql\Dialect;

/** @internal */
final class DatabaseFactory
{
    public static function dialect(string $url): Dialect
    {
        return Database::dialect(ConnectionFactory::driver($url));
    }

    /**
     * @param \Closure(): \PDO    $connection
     * @param \Closure(): Dialect $dialect
     */
    public static function create(\Closure $connection, \Closure $dialect, string $cacheDir, bool $autoReload, ?QueryLogger $logger): Database
    {
        try {
            $driver = $dialect()->driver();
        } catch (\InvalidArgumentException) {
            $driver = 'pgsql'; // the URL is not known yet: the cache is warmed up when an image is built
        }

        return new Database($connection, $cacheDir, $autoReload, $logger, $driver);
    }
}
