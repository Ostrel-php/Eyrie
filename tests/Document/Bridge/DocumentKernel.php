<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Bridge;

use Eyrie\Bridge\Symfony\EyrieBundle;
use Eyrie\Document\DocumentStore;
use Eyrie\Tests\Document\Fixtures\Web\Editor;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/** An application that only uses MongoDB. */
final class DocumentKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $url, bool $debug = false)
    {
        parent::__construct('documents', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new EyrieBundle();
        yield new SecurityBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/eyrie-documents-'.getmypid().($this->debug ? '-debug' : '');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir().'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false, 'validation' => ['enabled' => true]]);
        $container->extension('eyrie', ['documents' => $this->url, 'request_documents' => 'team.documents', 'paths' => [__DIR__.'/../Fixtures/Web', __DIR__.'/../Fixtures/WarmedDocuments.php']]);
        $container->extension('security', [
            'password_hashers' => [Editor::class => ['algorithm' => 'bcrypt', 'cost' => 5]],
            'providers' => ['editors' => ['eyrie' => ['class' => Editor::class, 'property' => 'email', 'password_property' => 'password']]],
            'firewalls' => ['main' => ['pattern' => '^/profile', 'stateless' => true, 'provider' => 'editors', 'http_basic' => ['realm' => 'test']]],
            'access_control' => [['path' => '^/profile', 'roles' => 'ROLE_USER']],
        ]);
        $services = $container->services();
        $services->set('team.documents', DocumentStore::class)->factory([service(DocumentStore::class), 'forTenant'])->args([1])->share(false);
        $services->set(EditorController::class)->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('id', '/editors/{id}')->controller([EditorController::class, 'show']);
        $routes->add('email', '/emails/{email:editor}')->controller([EditorController::class, 'show']);
        $routes->add('team', '/teams/{email}/{city}')->controller([EditorController::class, 'team']);
        $routes->add('profile', '/profile')->controller([EditorController::class, 'profile']);
    }
}
