<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Laravel;

use Eyrie\Bridge\Laravel\Auth\EntityUserProvider;
use Eyrie\Bridge\Laravel\EyrieServiceProvider;
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;
use Eyrie\Database;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Tests\Fixtures\Accounts\Account;
use Eyrie\Tests\Fixtures\Accounts\Member;
use Eyrie\Tests\TestCase;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

/** Entities in the authentication and the validation of Laravel (ADR 0032). */
final class EntitiesTest extends TestCase
{
    private Application $app;
    private Database $database;

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir());
        $this->app->instance('config', new Repository([
            'app' => ['debug' => false],
            'hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 5]],
            'auth' => ['providers' => ['users' => ['driver' => 'eyrie', 'model' => Account::class], 'wrong' => ['driver' => 'eyrie', 'model' => Member::class]]],
            'eyrie' => ['url' => self::url(), 'cache_path' => self::cache()],
        ]));
        $this->app->register(HashServiceProvider::class);
        $this->app->register(AuthServiceProvider::class);
        $this->app->register(EyrieServiceProvider::class);
        $this->app->boot();
        $this->database = $this->app->make(Database::class);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/../../Fixtures/Accounts');
        $this->database->insert(
            new Account('ada@example.com', password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4]), 'ada'),
            new Account('alan@example.com'),
        );
        $this->database->forTenant(1)->insert(new Member('first@example.com'));
        $this->database->forTenant(2)->insert(new Member('second@example.com'));
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
        Container::setInstance(null);
        new Filesystem()->remove(self::cache());
    }

    public function testAUserIsFoundByItsCredentials(): void
    {
        $provider = $this->provider();
        $ada = $provider->retrieveByCredentials(['email' => 'ada@example.com', 'password' => 'secret']);

        self::assertInstanceOf(Account::class, $ada);
        self::assertSame('ada', $ada->nickname);
        self::assertTrue($provider->validateCredentials($ada, ['password' => 'secret']));
        self::assertFalse($provider->validateCredentials($ada, ['password' => 'wrong']));
        self::assertFalse($provider->validateCredentials($ada, []));
        self::assertInstanceOf(Account::class, $provider->retrieveByCredentials(['email' => ['ada@example.com', 'nobody@example.com']]));
        self::assertInstanceOf(Account::class, $provider->retrieveById('1'), 'the session and the cookies hold a text');
        self::assertNull($provider->retrieveById('1abc'));
        self::assertNull($provider->retrieveById(99));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function nobody(): iterable
    {
        yield 'unknown value' => [['email' => 'nobody@example.com']];
        yield 'password alone' => [['password' => 'secret']];
        yield 'null, which other users hold' => [['nickname' => null]];
        yield 'number that MySQL finds equal to a text' => [['email' => 0]];
        yield 'empty list' => [['email' => []]];
        yield 'structure' => [['email' => [['ada@example.com']]]];
    }

    /** @param array<string, mixed> $credentials */
    #[DataProvider('nobody')]
    public function testTheseCredentialsIdentifyNobody(array $credentials): void
    {
        self::assertNull($this->provider()->retrieveByCredentials($credentials));
    }

    public function testCredentialsSharedByTwoUsersAreRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Several '.Account::class.' have the same $level');
        $this->provider()->retrieveByCredentials(['level' => 1, 'password' => 'secret']);
    }

    public function testTheRememberTokenIsWritten(): void
    {
        $provider = $this->provider();
        $ada = $provider->retrieveById(1) ?? self::fail();
        self::assertNull($provider->retrieveByToken(1, ''), 'an empty token is not the one of a user without token');

        $provider->updateRememberToken($ada, 'token');

        self::assertInstanceOf(Account::class, $provider->retrieveByToken(1, 'token'));
        self::assertNull($provider->retrieveByToken(1, 'other'));
        self::assertNull($provider->retrieveByToken(99, 'token'));
    }

    public function testAPasswordIsHashedAgainWhenTheConfigurationChanges(): void
    {
        $provider = $this->provider();
        $ada = $provider->retrieveById(1) ?? self::fail();
        $provider->rehashPasswordIfRequired($ada, ['password' => 'secret']);

        $upgraded = $provider->retrieveById(1)?->getAuthPassword() ?? self::fail();
        self::assertSame(5, password_get_info($upgraded)['options']['cost'] ?? null);
        self::assertTrue(password_verify('secret', $upgraded));

        $provider->rehashPasswordIfRequired($ada, ['password' => 'secret']);
        self::assertSame($upgraded, $provider->retrieveById(1)?->getAuthPassword(), 'already up to date');
    }

    public function testTheModelImplementsAuthenticatable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The provider eyrie of config/auth.php needs a model');
        $this->app->make(AuthManager::class)->createUserProvider('wrong');
    }

    public function testTheRulesReadTheEntities(): void
    {
        self::assertSame(['The value is taken.'], $this->errors('ada@example.com', new Unique(Account::class, 'email')));
        self::assertSame([], $this->errors('new@example.com', new Unique(Account::class, 'email')));
        self::assertSame([], $this->errors('ada@example.com', new Unique(Account::class, 'email', ignore: $this->database->from(Account::class)->where(static fn (Account $a) => 1 === $a->id)->first())));

        self::assertSame([], $this->errors('1', new Exists(Account::class, 'id')));
        foreach (['99', 'abc', [1]] as $value) {
            self::assertSame(['The value is unknown.'], $this->errors($value, new Exists(Account::class, 'id')));
        }
    }

    public function testTheRulesReadTheDatabaseGiven(): void
    {
        self::assertSame([], $this->errors('second@example.com', new Unique(Member::class, 'email', db: $this->database->forTenant(1))));
        self::assertSame(['The value is taken.'], $this->errors('second@example.com', new Unique(Member::class, 'email', db: $this->database->forTenant(2))));
        self::assertSame(['The value is unknown.'], $this->errors('second@example.com', new Exists(Member::class, 'email', $this->database->forTenant(1))));
    }

    private function provider(): EntityUserProvider
    {
        $provider = $this->app->make(AuthManager::class)->createUserProvider('users');
        self::assertInstanceOf(EntityUserProvider::class, $provider);

        return $provider;
    }

    /** @return list<string> */
    private function errors(mixed $value, Unique|Exists $rule): array
    {
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'validation', ['unique' => 'The :attribute is taken.', 'exists' => 'The :attribute is unknown.']);

        return array_values(new Factory(new Translator($loader, 'en'), $this->app)->make(['value' => $value], ['value' => [$rule]])->errors()->all());
    }

    private static function cache(): string
    {
        return sys_get_temp_dir().'/eyrie-laravel-entities-'.getmypid();
    }
}
