<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony;

use Eyrie\Bridge\ConnectionFactory;
use Eyrie\Bridge\Symfony\CacheWarmer\QueryCacheWarmer;
use Eyrie\Bridge\Symfony\Command\LintCommand;
use Eyrie\Bridge\Symfony\Profiler\EyrieDataCollector;
use Eyrie\Bridge\Symfony\Profiler\QueryLog;
use Eyrie\Database;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * Registers Eyrie in a Symfony application: the Database service, the warm-up of the query cache,
 * the eyrie:lint command and, in debug, a profiler panel.
 */
final class EyrieBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('url')
                    ->info('PostgreSQL connection URL, such as "postgresql://user:password@host:5432/database".')
                    ->defaultValue('%env(DATABASE_URL)%')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('paths')
                    ->info('Directories or files holding the queries, translated into the cache when it is warmed up.')
                    ->defaultValue(['%kernel.project_dir%/src'])
                    ->scalarPrototype()->end()
                ->end()
            ->end();
    }

    /** @param array{url: string, paths: list<string>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $debug = (bool) $builder->getParameter('kernel.debug');

        $services->set('eyrie.connection', \PDO::class)
            ->factory([ConnectionFactory::class, 'fromUrl'])
            ->args([$config['url']])
            ->share(false); // created again when the connection is lost

        $services->set(Database::class)
            ->public()
            ->args([service_closure('eyrie.connection'), param('kernel.cache_dir').'/eyrie', $debug, $debug ? service(QueryLog::class) : null]);
        $services->alias('eyrie', Database::class)->public();

        $services->set(QueryCacheWarmer::class)
            ->args([$config['paths'], $debug])
            ->tag('kernel.cache_warmer');

        $services->set(LintCommand::class)
            ->args([$config['paths']])
            ->tag('console.command');

        if ($debug) {
            $services->set(QueryLog::class)->tag('kernel.reset', ['method' => 'reset']);
            $services->set(EyrieDataCollector::class)
                ->args([service(QueryLog::class), service(Database::class)])
                ->tag('data_collector', ['id' => 'eyrie', 'template' => '@Eyrie/collector.html.twig']);
        }
    }

    /** The templates are next to this class, in templates/. */
    public function getPath(): string
    {
        return __DIR__;
    }
}
