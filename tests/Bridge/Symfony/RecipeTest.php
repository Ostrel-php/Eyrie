<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\EyrieBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\Yaml\Yaml;

/** The Flex recipe stays in line with the configuration of the bundle. */
final class RecipeTest extends TestCase
{
    private const string RECIPE = __DIR__.'/../../../recipe/ostrel-php/eyrie/0.3';

    public function testManifestRegistersTheBundle(): void
    {
        $manifest = json_decode((string) file_get_contents(self::RECIPE.'/manifest.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($manifest);
        self::assertSame([EyrieBundle::class => ['all']], $manifest['bundles']);
        self::assertSame(['config/' => '%CONFIG_DIR%/'], $manifest['copy-from-recipe']);
        self::assertIsArray($manifest['env']);
        foreach (array_keys($manifest['env']) as $name) {
            self::assertStringStartsWith('#', (string) $name, 'an active variable would replace the DATABASE_URL of another package');
        }
    }

    public function testConfigurationIsTheDefaultOne(): void
    {
        self::assertSame(self::process([]), self::process(self::yaml(self::recipe())));
    }

    public function testEveryOptionIsListedWithItsDefault(): void
    {
        $uncommented = self::yaml((string) preg_replace('/^(\s*)# ([a-z_]+: .*)$/m', '$1$2', self::recipe()));

        self::assertSame(self::process([]), self::process($uncommented));
        self::assertSame(array_keys(self::process([])), array_keys($uncommented));
    }

    private static function recipe(): string
    {
        return (string) file_get_contents(self::RECIPE.'/config/packages/eyrie.yaml');
    }

    /** @return array<mixed> */
    private static function yaml(string $content): array
    {
        $parsed = Yaml::parse($content);
        self::assertIsArray($parsed);
        self::assertIsArray($parsed['eyrie'] ?? null);

        $config = $parsed['eyrie'];
        ksort($config);

        return $config;
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private static function process(array $config): array
    {
        $extension = new EyrieBundle()->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);
        $processed = new Processor()->processConfiguration($configuration, [$config]);
        ksort($processed);

        return $processed;
    }
}
