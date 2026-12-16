<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\EyrieBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param list<string> $paths */
    public function __construct(private readonly array $paths, bool $debug = true, private readonly string $host = 'db', private readonly ?string $url = null)
    {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new EyrieBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/eyrie-symfony-'.getmypid().'/'.md5(implode(',', [$this->host, $this->url, ...$this->paths])).($this->debug ? '-debug' : '');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir().'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        $container->extension('eyrie', [
            'url' => $this->url ?? \sprintf('postgresql://%s:%s@%s:5432/eyrie', getenv('DB_USER') ?: 'eyrie', getenv('DB_PASSWORD') ?: 'eyrie', $this->host),
            'paths' => $this->paths,
            'ignored_tables' => ['ignored_*'],
            'ignored_columns' => ['users.ignored_*'],
        ]);
    }
}
