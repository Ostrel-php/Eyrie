<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\EyrieBundle;
use Eyrie\Database;
use Eyrie\Tests\Fixtures\Accounts\Account;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/** An application with entities in its controllers, its validation and its authentication. */
final class WebKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $url)
    {
        parent::__construct('web', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new EyrieBundle(); // before the one of the security, whose extension it extends
        yield new SecurityBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/eyrie-symfony-'.getmypid().'/web-'.md5($this->url);
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir().'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false, 'validation' => ['enabled' => true]]);
        $container->extension('eyrie', ['url' => $this->url, 'paths' => [__DIR__.'/../../Fixtures/Accounts'], 'request_database' => 'shop.database']);
        $container->extension('security', [
            'password_hashers' => [Account::class => ['algorithm' => 'bcrypt', 'cost' => 5]],
            'providers' => ['accounts' => ['eyrie' => ['class' => Account::class, 'property' => 'email', 'password_property' => 'password']]],
            'firewalls' => ['main' => ['pattern' => '^/profile', 'stateless' => true, 'provider' => 'accounts', 'http_basic' => ['realm' => 'test']]],
            'access_control' => [['path' => '^/profile', 'roles' => 'ROLE_USER']],
        ]);
        $services = $container->services();
        $services->set(ShopDatabase::class)->args([service(Database::class), service('request_stack')]);
        $services->set('shop.database', Database::class)->factory([service(ShopDatabase::class), 'get'])->share(false);
        $services->set(DecodedId::class)->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'decode', 'priority' => 16]);
        $services->set(ShopResolver::class)->tag('controller.argument_value_resolver');
        $services->set(EntityController::class)->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('id', '/accounts/{id}')->controller([EntityController::class, 'show']);
        $routes->add('name', '/named/{account}')->controller([EntityController::class, 'show']);
        $routes->add('given', '/given/{number}')->controller([EntityController::class, 'given']);
        $routes->add('email', '/emails/{address}')->controller([EntityController::class, 'mapped']);
        $routes->add('optional', '/optional/{id}')->controller([EntityController::class, 'optional']);
        $routes->add('member', '/members/{id}')->controller([EntityController::class, 'member']);
        $routes->add('wrong', '/wrong/{id}')->controller([EntityController::class, 'wrong']);
        $routes->add('slug', '/slugs/{email:account}')->controller([EntityController::class, 'show']);
        $routes->add('renamed', '/renamed/{address:account.email}')->controller([EntityController::class, 'show']);
        $routes->add('both', '/both/{nickname:account}/{level:account}')->controller([EntityController::class, 'show']);
        $routes->add('seat', '/accounts/{account}/seats/{number}')->controller([EntityController::class, 'seat']);
        $routes->add('composite', '/seats/{id}')->controller([EntityController::class, 'composite']);
        $routes->add('badge', '/badges/{token}')->controller([EntityController::class, 'badge']);
        $routes->add('owner', '/badges/{token}/owner')->controller([EntityController::class, 'owner']);
        $routes->add('source', '/sources/{id}')->controller([EntityController::class, 'source']);
        $routes->add('disabled', '/disabled/{id}')->controller([EntityController::class, 'disabled']);
        $routes->add('application', '/shops/{id}')->controller([EntityController::class, 'shop']);
        $routes->add('profile', '/profile')->controller([EntityController::class, 'profile']);
    }
}
