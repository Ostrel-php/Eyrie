<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Security;

use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\UserProvider\UserProviderFactoryInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The provider `eyrie` of `security.yaml`: `providers: { users: { eyrie: { class: App\Entity\User, property: email } } }`.
 *
 * @internal
 */
final class EntityUserProviderFactory implements UserProviderFactoryInterface
{
    /** @param array{class: string, property: string, password_property: string|null} $config */
    public function create(ContainerBuilder $container, string $id, array $config): void
    {
        $provider = new ChildDefinition('eyrie.security.user_provider');
        $container->getReflectionClass($config['class'], false); // the container is built again when the class changes
        if (DocumentMetadata::isDocument($config['class'])) {
            $provider->replaceArgument(0, new Reference(DocumentStore::class));
        }
        $container->setDefinition($id, $provider)
            ->addArgument($config['class'])
            ->addArgument($config['property'])
            ->addArgument($config['password_property']);
    }

    public function getKey(): string
    {
        return 'eyrie';
    }

    /** @param ArrayNodeDefinition $builder */
    public function addConfiguration(NodeDefinition $builder): void
    {
        $builder
            ->children()
                ->scalarNode('class')
                    ->info('The entity, or the document, of the users.')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('property')
                    ->info('The property holding their identifier, such as "email".')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('password_property')
                    ->info('The property holding the hash of their password, written again when the algorithm changes.')
                    ->defaultNull()
                ->end()
            ->end();
    }
}
