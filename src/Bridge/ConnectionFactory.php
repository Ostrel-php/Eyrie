<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

/**
 * Creates the PDO connection of Eyrie from a database URL, as DATABASE_URL in Symfony, or from the
 * parameters of a connection, as in the database configuration of Laravel.
 */
final class ConnectionFactory
{
    /** `postgresql://user:password@host:5432/database?...`; the query string, such as serverVersion, is ignored. */
    public static function fromUrl(string $url): \PDO
    {
        $parts = parse_url($url);
        if (false === $parts || !\in_array($parts['scheme'] ?? null, ['postgresql', 'postgres', 'pgsql'], true)) {
            throw new \InvalidArgumentException('Eyrie supports PostgreSQL only: expected a postgresql:// URL');
        }

        return self::fromParameters([
            'host' => $parts['host'] ?? 'localhost',
            'port' => $parts['port'] ?? 5432,
            'database' => ltrim(rawurldecode($parts['path'] ?? ''), '/'),
            'username' => isset($parts['user']) ? rawurldecode($parts['user']) : null,
            'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
        ]);
    }

    /** @param array{host?: string, port?: int|string, database: string, username?: ?string, password?: ?string} $parameters */
    public static function fromParameters(array $parameters): \PDO
    {
        $dsn = \sprintf('pgsql:host=%s;port=%s;dbname=%s', $parameters['host'] ?? 'localhost', $parameters['port'] ?? 5432, $parameters['database']);

        return new \PDO($dsn, $parameters['username'] ?? null, $parameters['password'] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }
}
