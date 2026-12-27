<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony;

use Eyrie\Bridge\ConnectionFactory;
use Eyrie\Bridge\Console\CheckIndexesCommand;
use Eyrie\Bridge\Console\CheckSchemaCommand;
use Eyrie\Bridge\Console\CreateIndexesCommand;
use Eyrie\Bridge\Console\GenerateMigrationCommand;
use Eyrie\Bridge\Console\MigrationStatusCommand;
use Eyrie\Bridge\Console\RunMigrationsCommand;
use Eyrie\Bridge\DocumentStoreFactory;
use Eyrie\Bridge\Symfony\CacheWarmer\QueryCacheWarmer;
use Eyrie\Bridge\Symfony\Command\LintCommand;
use Eyrie\Bridge\Symfony\Profiler\EyrieDataCollector;
use Eyrie\Bridge\Symfony\Profiler\QueryLog;
use Eyrie\Bridge\Symfony\Security\EntityUserProvider;
use Eyrie\Bridge\Symfony\Security\EntityUserProviderFactory;
use Eyrie\Bridge\Symfony\Validator\UniqueEntityValidator;
use Eyrie\Bridge\Symfony\ValueResolver\EntityValueResolver;
use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Indexes;
use Eyrie\Schema\Migrations;
use Eyrie\Sql\Dialect;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Validator\Constraint;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * Registers Eyrie in a Symfony application: the Database service, the DocumentStore one with a URL of MongoDB, the warm-up of the query cache,
 * the eyrie:lint and migration commands and, in debug, a profiler panel.
 */
final class EyrieBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('url')
                    ->info('Connection URL, such as "postgresql://user:password@host:5432/database", "mysql://user:password@host:3306/database", "mariadb://..." or "sqlite:///:memory:".')
                    ->defaultValue('%env(resolve:DATABASE_URL)%')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('persistent')
                    ->info('Keep the connection of a php-fpm process for its next requests. The database then holds one connection for each process.')
                    ->defaultFalse()
                ->end()
                ->scalarNode('request_database')
                    ->info('Service giving the database of a request to the controller arguments and to UniqueEntity: an Eyrie\\Database with "shared: false", such as the one of a tenant.')
                    ->defaultValue(Database::class)
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('documents')
                    ->info('Experimental: URL of MongoDB for the document mapper, which names the database: "mongodb://user:password@host:27017/database?replicaSet=rs0".')
                    ->defaultNull()
                ->end()
                ->scalarNode('request_documents')
                    ->info('The same as request_database for the documents: an Eyrie\\Document\\DocumentStore.')
                    ->defaultValue(DocumentStore::class)
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('paths')
                    ->info('Directories or files holding the entities and the documents, and the queries translated into the cache when it is warmed up.')
                    ->defaultValue(['%kernel.project_dir%/src'])
                    ->scalarPrototype()->end()
                ->end()
                ->scalarNode('migrations')
                    ->info('Directory of the SQL migrations.')
                    ->defaultValue('%kernel.project_dir%/migrations')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('ignored_tables')
                    ->info('Tables left alone by the migrations and the schema check: names or patterns, such as "messenger_*".')
                    ->scalarPrototype()->end()
                ->end()
                ->scalarNode('functions')
                    ->info('Directory of the functions and procedures of the database, one for each .sql file.')
                    ->defaultValue('%kernel.project_dir%/database')
                ->end()
                ->arrayNode('ignored_functions')
                    ->info('Functions and triggers whose removal is never proposed: names or patterns.')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('ignored_columns')
                    ->info('Columns left alone by the migrations and the schema check: "table.column", or patterns such as "*.legacy_*".')
                    ->scalarPrototype()->end()
                ->end()
            ->end();
    }

    /** @param array{url: string, persistent: bool, request_database: string, documents: string|null, request_documents: string, paths: list<string>, migrations: string, ignored_tables: list<string>, ignored_columns: list<string>, functions: string|null, ignored_functions: list<string>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $debug = (bool) $builder->getParameter('kernel.debug');

        $services->set('eyrie.connection', \PDO::class)
            ->factory([ConnectionFactory::class, 'fromUrl'])
            ->args([$config['url'], $config['persistent']])
            ->share(false); // created again when the connection is lost

        // read from the URL when the database is first used
        $services->set('eyrie.dialect', Dialect::class)
            ->factory([DatabaseFactory::class, 'dialect'])
            ->args([$config['url']]);

        $services->set(Database::class)
            ->public()
            ->factory([DatabaseFactory::class, 'create'])
            ->args([service_closure('eyrie.connection'), service_closure('eyrie.dialect'), param('kernel.cache_dir').'/eyrie', $debug, $debug ? service(QueryLog::class) : null]);
        $services->alias('eyrie', Database::class)->public();

        if (null !== $config['documents']) {
            $services->set(DocumentStore::class)
                ->public()
                ->factory([DocumentStoreFactory::class, 'fromUrl'])
                ->args([$config['documents'], param('kernel.cache_dir').'/eyrie', $debug, $debug ? service(QueryLog::class) : null]);
            $services->set(Indexes::class)->args([service(DocumentStore::class), $config['paths']]);
            foreach ([CheckIndexesCommand::class, CreateIndexesCommand::class] as $command) {
                $services->set($command)->args([service(Indexes::class)])->tag('console.command');
            }
        }
        // the application can also define the store itself
        $documents = null === $config['documents'] && DocumentStore::class === $config['request_documents'] ? null : service_closure($config['request_documents']);

        $services->set(EntityValueResolver::class)
            ->args([service_closure($config['request_database']), false, $documents])
            ->tag('controller.argument_value_resolver', ['priority' => 110, 'name' => EntityValueResolver::class]); // before the attributes of the request
        $services->set('eyrie.id_value_resolver', EntityValueResolver::class)
            ->args([service_closure($config['request_database']), true, $documents])
            ->tag('controller.argument_value_resolver', ['priority' => -10, 'name' => 'eyrie.id']); // after the resolvers of the application
        if (class_exists(Constraint::class)) {
            $services->set(UniqueEntityValidator::class)
                ->args([service_closure($config['request_database']), $documents])
                ->tag('validator.constraint_validator');
        }
        if (interface_exists(UserProviderInterface::class)) {
            $services->set('eyrie.security.user_provider', EntityUserProvider::class)->abstract()->args([service(Database::class)]);
        }

        $services->set(QueryCacheWarmer::class)
            ->args([$config['paths'], $debug, service_closure(Database::class)])
            ->tag('kernel.cache_warmer');

        $services->set(LintCommand::class)
            ->args([$config['paths']])
            ->tag('console.command');

        $services->set(Migrations::class)->args([service(Database::class), $config['migrations'], $config['paths'], $config['ignored_tables'], $config['ignored_columns'], $config['functions'], $config['ignored_functions']]);
        foreach ([GenerateMigrationCommand::class, RunMigrationsCommand::class, MigrationStatusCommand::class, CheckSchemaCommand::class] as $command) {
            $services->set($command)->args([service(Migrations::class)])->tag('console.command');
        }

        if ($debug) {
            $services->set(QueryLog::class)->tag('kernel.reset', ['method' => 'reset']);
            $services->set(EyrieDataCollector::class)
                ->args([service(QueryLog::class), service(Database::class), null === $config['documents'] ? null : service(DocumentStore::class)])
                ->tag('data_collector', ['id' => 'eyrie', 'template' => '@Eyrie/collector.html.twig']);
        }
    }

    public function build(ContainerBuilder $container): void
    {
        $security = $container->hasExtension('security') ? $container->getExtension('security') : null;
        if ($security instanceof SecurityExtension) {
            $security->addUserProviderFactory(new EntityUserProviderFactory());
        }
    }

    /** The templates are next to this class, in templates/. */
    public function getPath(): string
    {
        return __DIR__;
    }
}
