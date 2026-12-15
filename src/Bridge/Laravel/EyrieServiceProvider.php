<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel;

use Eyrie\Bridge\ConnectionFactory;
use Eyrie\Bridge\Console\CheckSchemaCommand;
use Eyrie\Bridge\Console\GenerateMigrationCommand;
use Eyrie\Bridge\Console\MigrationStatusCommand;
use Eyrie\Bridge\Console\RunMigrationsCommand;
use Eyrie\Bridge\Laravel\Console\ClearCommand;
use Eyrie\Bridge\Laravel\Console\WarmCommand;
use Eyrie\Database;
use Eyrie\Schema\Migrations;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Registers Eyrie in a Laravel application: the Database singleton, safe with Octane as it keeps no state
 * tied to a request, the eyrie:warm and eyrie:clear commands, run by php artisan optimize and optimize:clear, and
 * the migration commands.
 */
final class EyrieServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/eyrie.php', 'eyrie');

        $this->app->singleton(Database::class, static function (Application $app): Database {
            $config = $app->make(Repository::class);

            return new Database(static fn () => self::connection($config), self::string($config, 'eyrie.cache_path'), (bool) $config->get('app.debug'));
        });
        $this->app->alias(Database::class, 'eyrie');
        $this->app->singleton(Migrations::class, static function (Application $app): Migrations {
            $config = $app->make(Repository::class);

            return new Migrations(
                $app->make(Database::class),
                self::string($config, 'eyrie.migrations'),
                self::strings($config, 'eyrie.paths'),
                self::strings($config, 'eyrie.ignored_tables'),
                self::strings($config, 'eyrie.ignored_columns'),
                \is_string($config->get('eyrie.functions')) ? $config->get('eyrie.functions') : null,
                self::strings($config, 'eyrie.ignored_functions'),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/config/eyrie.php' => $this->app->configPath('eyrie.php')], 'eyrie-config');
        if ($this->app->runningInConsole()) {
            $this->commands([
                WarmCommand::class, ClearCommand::class,
                GenerateMigrationCommand::class, RunMigrationsCommand::class, MigrationStatusCommand::class, CheckSchemaCommand::class,
            ]);
            $this->optimizes(optimize: 'eyrie:warm', clear: 'eyrie:clear');
        }
    }

    private static function connection(Repository $config): \PDO
    {
        $persistent = (bool) $config->get('eyrie.persistent');
        $url = $config->get('eyrie.url');
        if (\is_string($url) && '' !== $url) {
            return ConnectionFactory::fromUrl($url, $persistent);
        }
        $name = $config->get('eyrie.connection') ?? $config->get('database.default');
        $connection = $config->get('database.connections.'.(\is_string($name) ? $name : ''));
        if (!\is_array($connection) || 'pgsql' !== ($connection['driver'] ?? null)) {
            throw new \InvalidArgumentException('Eyrie supports PostgreSQL only: set eyrie.url, or eyrie.connection to a pgsql connection');
        }
        if (isset($connection['url']) && \is_string($connection['url']) && '' !== $connection['url']) {
            return ConnectionFactory::fromUrl($connection['url'], $persistent);
        }

        return ConnectionFactory::fromParameters([
            'host' => \is_string($connection['host'] ?? null) ? $connection['host'] : 'localhost',
            'port' => \is_int($connection['port'] ?? null) || \is_string($connection['port'] ?? null) ? $connection['port'] : 5432,
            'database' => \is_string($connection['database'] ?? null) ? $connection['database'] : '',
            'username' => \is_string($connection['username'] ?? null) ? $connection['username'] : null,
            'password' => \is_string($connection['password'] ?? null) ? $connection['password'] : null,
        ], $persistent);
    }

    /** @return list<string> */
    private static function strings(Repository $config, string $key): array
    {
        $values = $config->get($key);

        return array_values(array_filter(\is_array($values) ? $values : [], is_string(...)));
    }

    private static function string(Repository $config, string $key): string
    {
        $value = $config->get($key);

        return \is_string($value) ? $value : throw new \InvalidArgumentException("The configuration $key must be a string");
    }
}
