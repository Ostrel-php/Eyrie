<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel;

use Eyrie\Bridge\ConnectionFactory;
use Eyrie\Bridge\Console\CheckIndexesCommand;
use Eyrie\Bridge\Console\CheckSchemaCommand;
use Eyrie\Bridge\Console\CreateIndexesCommand;
use Eyrie\Bridge\Console\GenerateMigrationCommand;
use Eyrie\Bridge\Console\MigrationStatusCommand;
use Eyrie\Bridge\Console\RunMigrationsCommand;
use Eyrie\Bridge\DocumentStoreFactory;
use Eyrie\Bridge\Laravel\Auth\EntityUserProvider;
use Eyrie\Bridge\Laravel\Console\ClearCommand;
use Eyrie\Bridge\Laravel\Console\WarmCommand;
use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Indexes;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Schema\Migrations;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\ServiceProvider;

/**
 * Registers Eyrie in a Laravel application: the Database and DocumentStore singletons, safe with Octane as they keep no state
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

            return new Database(static fn () => self::connection($config), self::string($config, 'eyrie.cache_path'), (bool) $config->get('app.debug'), driver: self::driver($config));
        });
        $this->app->alias(Database::class, 'eyrie');
        $this->app->singleton(DocumentStore::class, static function (Application $app): DocumentStore {
            $config = $app->make(Repository::class);

            return DocumentStoreFactory::fromUrl(self::string($config, 'eyrie.documents'), self::string($config, 'eyrie.cache_path'), (bool) $config->get('app.debug'));
        });
        $this->app->singleton(Indexes::class, static fn (Application $app): Indexes => new Indexes($app->make(DocumentStore::class), self::strings($app->make(Repository::class), 'eyrie.paths')));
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
        $this->callAfterResolving('auth', static function (AuthManager $auth): void {
            $auth->provider('eyrie', static function (Application $app, array $config): EntityUserProvider {
                $class = $config['model'] ?? null;
                if (!\is_string($class) || !is_subclass_of($class, Authenticatable::class)) {
                    throw new InvalidArgumentException('The provider eyrie of config/auth.php needs a model: an entity or a document that implements '.Authenticatable::class);
                }

                return new EntityUserProvider($app->make(DocumentMetadata::isDocument($class) ? DocumentStore::class : Database::class), $app->make(Hasher::class), $class);
            });
        });
        if ($this->app->runningInConsole()) {
            $this->commands([
                WarmCommand::class, ClearCommand::class,
                GenerateMigrationCommand::class, RunMigrationsCommand::class, MigrationStatusCommand::class, CheckSchemaCommand::class,
            ]);
            if (null !== $this->app->make(Repository::class)->get('eyrie.documents')) {
                $this->commands([CheckIndexesCommand::class, CreateIndexesCommand::class]);
            }
            $this->optimizes(optimize: 'eyrie:warm', clear: 'eyrie:clear');
        }
    }

    /** @internal */
    public static function driver(Repository $config): string
    {
        $connection = self::settings($config);

        return match (true) {
            \is_string($connection) => ConnectionFactory::driver($connection),
            \in_array($connection['driver'] ?? null, ['mysql', 'mariadb', 'sqlite'], true) => $connection['driver'],
            default => 'pgsql',
        };
    }

    /** @return string|array<mixed> a URL, or the parameters of a connection of Laravel */
    private static function settings(Repository $config): string|array
    {
        $url = $config->get('eyrie.url');
        if (\is_string($url) && '' !== $url) {
            return $url;
        }
        $name = $config->get('eyrie.connection') ?? $config->get('database.default');
        $connection = $config->get('database.connections.'.(\is_string($name) ? $name : ''));
        $connection = \is_array($connection) ? $connection : [];

        return \is_string($connection['url'] ?? null) && '' !== $connection['url'] ? $connection['url'] : $connection;
    }

    private static function connection(Repository $config): \PDO
    {
        $persistent = (bool) $config->get('eyrie.persistent');
        $connection = self::settings($config);
        if (\is_string($connection)) {
            return ConnectionFactory::fromUrl($connection, $persistent);
        }
        $driver = $connection['driver'] ?? null;
        if (!\in_array($driver, ['pgsql', 'mysql', 'mariadb', 'sqlite'], true)) {
            throw new InvalidArgumentException('Eyrie supports PostgreSQL, MySQL, MariaDB and SQLite: set eyrie.url, or eyrie.connection to a pgsql, mysql, mariadb or sqlite connection');
        }

        return ConnectionFactory::fromParameters([
            'driver' => $driver,
            'host' => \is_string($connection['host'] ?? null) ? $connection['host'] : 'localhost',
            'port' => \is_int($connection['port'] ?? null) || \is_string($connection['port'] ?? null) ? $connection['port'] : ('pgsql' === $driver ? 5432 : 3306),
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

        return \is_string($value) ? $value : throw new InvalidArgumentException("The configuration $key must be a string");
    }
}
