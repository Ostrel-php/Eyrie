<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\PDO\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;

/** Gives the connection of the test to Doctrine. */
final class PdoDriver implements Driver
{
    public function connect(array $params): Connection
    {
        $pdo = $params['driverOptions'][0] ?? null;

        return new Connection($pdo instanceof \PDO ? $pdo : throw new \LogicException('No connection'));
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return $this->driver()->getDatabasePlatform($versionProvider);
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return $this->driver()->getExceptionConverter();
    }

    private function driver(): Driver
    {
        return match (strstr((string) getenv('DB_DSN'), ':', true)) {
            'pgsql' => new Driver\PDO\PgSQL\Driver(),
            'mysql' => new Driver\PDO\MySQL\Driver(),
            default => new Driver\PDO\SQLite\Driver(),
        };
    }
}
