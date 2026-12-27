<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Bridge;

use Eyrie\Bridge\Laravel\Auth\EntityUserProvider;
use Eyrie\Bridge\Laravel\Console\WarmCommand;
use Eyrie\Bridge\Laravel\EyrieServiceProvider;
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;
use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Tests\Document\DocumentTestCase;
use Eyrie\Tests\Document\Fixtures\Team;
use Eyrie\Tests\Document\Fixtures\Web\Editor;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class LaravelIntegrationTest extends DocumentTestCase
{
    private Application $app;
    private DocumentStore $store;
    private Team $team;

    protected function setUp(): void
    {
        self::emptyDatabase();
        $this->app = $this->application(self::databaseUrl());
        $this->store = $this->app->make(DocumentStore::class);
        $this->team = new Team(1, 'Writers');
        $this->store->insert($this->team);
        $this->store->forTenant($this->team)->insert(new Editor('ada@example.com', password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4])));
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        new Filesystem()->remove(self::cacheDir().'/laravel');
    }

    public function testAUserComesFromItsDocument(): void
    {
        $provider = $this->app->make(AuthManager::class)->createUserProvider('users');
        self::assertInstanceOf(EntityUserProvider::class, $provider);
        $ada = $provider->retrieveByCredentials(['email' => 'ada@example.com', 'password' => 'secret']);
        self::assertInstanceOf(Editor::class, $ada);
        self::assertSame('Writers', $ada->team->name);
        self::assertTrue($provider->validateCredentials($ada, ['password' => 'secret']));
        self::assertNull($provider->retrieveByCredentials(['email' => 'nobody@example.com']));
        self::assertNull($provider->retrieveById('1'));

        $provider->updateRememberToken($ada, 'token');
        $provider->rehashPasswordIfRequired($ada, ['password' => 'secret']);
        $found = $provider->retrieveByToken($ada->getAuthIdentifier(), 'token');
        self::assertInstanceOf(Editor::class, $found);
        self::assertSame($ada->password, $found->password);
        self::assertStringStartsWith('$2y$05$', $found->password);
        self::assertSame(1, $found->version);
    }

    public function testTheRulesReadTheDocuments(): void
    {
        self::assertSame(['The value is taken.'], $this->errors('ada@example.com', new Unique(Editor::class, 'email', db: $this->store->allTenants())));
        self::assertSame([], $this->errors('grace@example.com', new Unique(Editor::class, 'email', db: $this->store->allTenants())));
        self::assertSame([], $this->errors((string) $this->team->id, new Exists(Team::class, 'id')));
        self::assertSame(['The value is unknown.'], $this->errors('wrong', new Exists(Team::class, 'id')));
    }

    public function testTheCommands(): void
    {
        $artisan = new Artisan($this->app, $this->app->make(Dispatcher::class), 'test');
        $artisan->setContainerCommandLoader();
        foreach (['eyrie:indexes:create' => '1 index(es) created', 'eyrie:indexes:check' => 'MongoDB has the indexes'] as $name => $expected) {
            $tester = new CommandTester($artisan->find($name));
            self::assertSame(0, $tester->execute([]), $name);
            self::assertStringContainsString($expected, $tester->getDisplay());
        }

        $warm = $this->app->make(WarmCommand::class);
        $warm->setLaravel($this->app);
        self::assertSame(0, $warm->run(new ArrayInput([]), $output = new BufferedOutput()));
        self::assertStringContainsString('10 query closure(s) translated', $output->fetch());
    }

    public function testTheUrlNamesTheDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must name its database');
        $this->application('mongodb://mongodb:27017/?replicaSet=rs0')->make(DocumentStore::class);
    }

    private function application(string $url): Application
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'app' => ['debug' => false],
            'hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 5]],
            'auth' => ['providers' => ['users' => ['driver' => 'eyrie', 'model' => Editor::class]]],
            'eyrie' => ['documents' => $url, 'cache_path' => self::cacheDir().'/laravel', 'paths' => [\dirname(__DIR__).'/Fixtures/Web', \dirname(__DIR__).'/Fixtures/WarmedDocuments.php']],
        ]));
        $app->register(HashServiceProvider::class);
        $app->register(AuthServiceProvider::class);
        $app->register(EyrieServiceProvider::class);
        $app->boot();

        return $app;
    }

    /** @return list<string> */
    private function errors(mixed $value, Unique|Exists $rule): array
    {
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'validation', ['unique' => 'The :attribute is taken.', 'exists' => 'The :attribute is unknown.']);

        return array_values(new Factory(new Translator($loader, 'en'), $this->app)->make(['value' => $value], ['value' => [$rule]])->errors()->all());
    }
}
