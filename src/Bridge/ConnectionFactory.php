<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge;

/**
 * Creates the PDO connection of Eyrie, to PostgreSQL, MySQL or SQLite, from a database URL, as DATABASE_URL in Symfony, or from the
 * parameters of a connection, as in the database configuration of Laravel.
 */
final class ConnectionFactory
{
    /** The driver of a URL, to give to Database before the connection is opened. */
    public static function driver(string $url): string
    {
        return match (true) {
            str_starts_with($url, 'sqlite') => 'sqlite',
            str_starts_with($url, 'mysql') => 'mysql',
            default => 'pgsql',
        };
    }

    /**
     * `postgresql://user:password@host:5432/database?...` or `mysql://user:password@host:3306/database?...`; the query string,
     * such as serverVersion, is ignored.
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
        if (false === $parts || !\in_array($parts['scheme'] ?? null, ['postgresql', 'postgres', 'pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException('Eyrie supports PostgreSQL, MySQL and SQLite: expected a postgresql://, mysql:// or sqlite:// URL');
        }

        return self::fromParameters([
            'driver' => 'mysql' === $parts['scheme'] ? 'mysql' : 'pgsql',
            'host' => $parts['host'] ?? 'localhost',
            ...isset($parts['port']) ? ['port' => $parts['port']] : [],
            'database' => ltrim(rawurldecode($parts['path'] ?? ''), '/'),
            'username' => isset($parts['user']) ? rawurldecode($parts['user']) : null,
            'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
        ], $persistent);
    }

    /** @param array{driver?: 'pgsql'|'mysql'|'sqlite', host?: string, port?: int|string, database: string, username?: ?string, password?: ?string} $parameters */
    public static function fromParameters(array $parameters, bool $persistent = false): \PDO
    {
        $host = $parameters['host'] ?? 'localhost';
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_PERSISTENT => $persistent];
        $dsn = match ($parameters['driver'] ?? 'pgsql') {
            'sqlite' => 'sqlite:'.$parameters['database'],
            'mysql' => \sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $parameters['port'] ?? 3306, $parameters['database']),
            'pgsql' => \sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $parameters['port'] ?? 5432, $parameters['database']),
        };
        if ('mysql' === ($parameters['driver'] ?? null)) {
            // an UPDATE counts the rows that it finds, as the other databases do, and not only the ones that it changes
            $options[\Pdo\Mysql::ATTR_FOUND_ROWS] = true;
            // of several statements in one text, PDO would only report the errors of the first one
            $options[\Pdo\Mysql::ATTR_MULTI_STATEMENTS] = false;
        }

        return \PDO::connect($dsn, $parameters['username'] ?? null, $parameters['password'] ?? null, $options);
    }
}
