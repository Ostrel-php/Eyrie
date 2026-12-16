<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

/**
 * Creates the PDO connection of Eyrie, to PostgreSQL or SQLite, from a database URL, as DATABASE_URL in Symfony, or from the
 * parameters of a connection, as in the database configuration of Laravel.
 */
final class ConnectionFactory
{
    /** The driver of a URL, to give to Database before the connection is opened. */
    public static function driver(string $url): string
    {
        return str_starts_with($url, 'sqlite') ? 'sqlite' : 'pgsql';
    }

    /**
     * `postgresql://user:password@host:5432/database?...`; the query string, such as serverVersion, is ignored.
     * `sqlite:///relative/path.db`, `sqlite:////absolute/path.db` or `sqlite:///:memory:`, as for Doctrine.
     *
     * @param bool $persistent keeps the connection of a php-fpm process for its next requests
     */
    public static function fromUrl(string $url, bool $persistent = false): \PDO
    {
        if (1 === preg_match('#^sqlite3?:(?://[^/]*/)?([^?]+)#', $url, $m)) {
            return self::fromParameters(['driver' => 'sqlite', 'database' => rawurldecode($m[1])], $persistent);
        }
        $parts = parse_url($url);
        if (false === $parts || !\in_array($parts['scheme'] ?? null, ['postgresql', 'postgres', 'pgsql'], true)) {
            throw new \InvalidArgumentException('Eyrie supports PostgreSQL and SQLite: expected a postgresql:// or sqlite:// URL');
        }

        return self::fromParameters([
            'host' => $parts['host'] ?? 'localhost',
            'port' => $parts['port'] ?? 5432,
            'database' => ltrim(rawurldecode($parts['path'] ?? ''), '/'),
            'username' => isset($parts['user']) ? rawurldecode($parts['user']) : null,
            'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
        ], $persistent);
    }

    /** @param array{driver?: 'pgsql'|'sqlite', host?: string, port?: int|string, database: string, username?: ?string, password?: ?string} $parameters */
    public static function fromParameters(array $parameters, bool $persistent = false): \PDO
    {
        $dsn = 'sqlite' === ($parameters['driver'] ?? null)
            ? 'sqlite:'.$parameters['database']
            : \sprintf('pgsql:host=%s;port=%s;dbname=%s', $parameters['host'] ?? 'localhost', $parameters['port'] ?? 5432, $parameters['database']);

        return \PDO::connect($dsn, $parameters['username'] ?? null, $parameters['password'] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_PERSISTENT => $persistent]);
    }
}
