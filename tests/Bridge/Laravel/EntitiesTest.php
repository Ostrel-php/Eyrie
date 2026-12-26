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
use Eyrie\Tests\Fixtures\Accounts\Badge;
use Eyrie\Tests\Fixtures\Accounts\Client;
use Eyrie\Tests\Fixtures\Accounts\Contact;
use Eyrie\Tests\Fixtures\Accounts\Guest;
use Eyrie\Tests\Fixtures\Accounts\Member;
use Eyrie\Tests\Fixtures\Accounts\Rank;
use Eyrie\Tests\Fixtures\Accounts\Shop;
use Eyrie\Tests\Fixtures\AccountsPartial\Voucher;
use Eyrie\Tests\Fixtures\Filters\Only;
use Eyrie\Tests\TestCase;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Auth\SessionGuard;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Cookie\CookieJar;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Stringable;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;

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
        unset($this->database, $this->app); // closes the connection: PHPUnit keeps the test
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
        self::assertNull($provider->retrieveById('+1'));
        self::assertInstanceOf(Account::class, $provider->retrieveByCredentials(['email' => new Stringable('ada@example.com')]));
        self::assertNull($provider->retrieveById(99));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function nobody(): iterable
    {
        yield 'unknown value' => [['email' => 'nobody@example.com']];
        yield 'password alone' => [['password' => 'secret']];
        yield 'null, which other users hold' => [['nickname' => null]];
        yield 'number that MySQL finds equal to a text' => [['email' => 0]];
        yield 'text cut by PostgreSQL' => [['email' => "ada@example.com\0x"]];
        yield 'list of several users' => [['email' => ['ada@example.com', 'alan@example.com']]];
        yield 'text object cut by PostgreSQL' => [['email' => new Stringable("ada@example.com\0x")]];
        yield 'identifier written another way' => [['id' => '01']];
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

    /** Through the guard, which gives the token to the user before it calls the provider. */
    public function testTheGuardRemembersAUserUntilItLogsOut(): void
    {
        $login = $this->guard(null);
        self::assertTrue($login->attempt(['email' => 'ada@example.com', 'password' => 'secret'], true));
        $queued = $login->getCookieJar()->getQueuedCookies()[0] ?? null;
        self::assertInstanceOf(Cookie::class, $queued);
        $cookie = $queued->getValue();

        $remembered = $this->guard($cookie);
        self::assertSame(1, $remembered->user()?->getAuthIdentifier(), 'a new session, with the cookie');
        $remembered->logout();
        self::assertNull($this->guard($cookie)->user(), 'the token of a stolen cookie is revoked');
    }

    public function testAnotherIdentifierThanThePrimaryKey(): void
    {
        $this->database->insert($shop = new Shop('first'));
        $this->database->forTenant($shop)->insert(new Client(2, 'first@example.com', password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4])), new Client(1, 'second@example.com'));
        $provider = new EntityUserProvider($this->database, $this->app->make(Hasher::class), Client::class);
        $client = $provider->retrieveById(2);
        self::assertInstanceOf(Client::class, $client);

        self::assertSame(['first@example.com', 'first'], [$client->email, $client->shop->name]);
        $provider->rehashPasswordIfRequired($client, ['password' => 'secret']);
        $provider->updateRememberToken($client, 'no column holds it');
        self::assertSame(5, password_get_info($provider->retrieveById(2)?->getAuthPassword() ?? '')['options']['cost'] ?? null);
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

    public function testAnIdentifierIsNamedByAProperty(): void
    {
        $this->database->insert($first = new Shop('first'), $second = new Shop('second'));
        $this->database->forTenant($first)->insert(new Client(1, 'shared@example.com'));
        $this->database->forTenant($second)->insert(new Client(2, 'shared@example.com'));
        $provider = new EntityUserProvider($this->database, $this->app->make(Hasher::class), Client::class);
        $client = $provider->retrieveById(2);
        self::assertInstanceOf(Client::class, $client);
        self::assertSame('second', $client->shop->name, 'every tenant is read');

        $this->expectException(LogicException::class);
        $provider->retrieveByCredentials(['email' => 'shared@example.com']);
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
        foreach (['0001', '+1', 1.0] as $value) {
            self::assertSame(['The value is taken.'], $this->errors($value, new Unique(Account::class, 'id')), 'written another way');
        }
        foreach (['99', 'abc', '1abc', [1], 1.5, 1e25, true, '99999999999999999999'] as $value) {
            self::assertSame(['The value is unknown.'], $this->errors($value, new Exists(Account::class, 'id')));
        }
    }

    /** @return iterable<string, array{string, mixed, bool}> */
    public static function values(): iterable
    {
        yield 'int of an enum' => ['rank', '2', true];
        yield 'int of an enum, unused' => ['rank', '1', false];
        yield 'not a case of the enum' => ['rank', '9', false];
        yield 'relation' => ['owner', '1', true];
        yield 'relation, unused' => ['owner', '2', false];
        yield 'not the key of a relation' => ['owner', 'abc', false];
        yield 'float' => ['score', '0', true];
        yield 'not a float' => ['score', 'abc', false];
        yield 'bool' => ['active', '0', true];
        yield 'not a bool' => ['active', 'abc', false];
        yield 'uuid' => ['token', '018f2f6e-7b5a-7c3d-8e9f-0123456789ab', true];
        yield 'not a uuid' => ['token', 'abc', false];
        yield 'decimal' => ['price', '0.00', true];
        yield 'not a decimal' => ['price', 'abc', false];
    }

    #[DataProvider('values')]
    public function testTheTextsOfAFormAreConverted(string $property, mixed $value, bool $exists): void
    {
        $ada = $this->database->from(Account::class)->where(static fn (Account $a) => 1 === $a->id)->first() ?? self::fail();
        $this->database->insert(new Badge($ada, 'only', Rank::Senior, token: '018f2f6e-7b5a-7c3d-8e9f-0123456789ab'));

        self::assertSame($exists ? [] : ['The value is unknown.'], $this->errors($value, new Exists(Badge::class, $property)));
        self::assertSame($exists ? ['The value is taken.'] : [], $this->errors($value, new Unique(Badge::class, $property)));
    }

    /** @return iterable<string, array{string, mixed, bool}> */
    public static function dates(): iterable
    {
        yield 'in the time zone of PHP' => ['arrival', '2026-07-01 10:00:00', true];
        yield 'with its own time zone' => ['arrival', '2026-07-01T08:00:00Z', true];
        yield 'the same text in UTC' => ['arrival', '2026-07-01 12:00:00', false];
        yield 'relative' => ['arrival', 'tomorrow', false];
        yield 'not a day' => ['arrival', '2026-02-31', false];
        yield 'text in a date column' => ['birthday', '2000-01-02', true];
        yield 'not a date in a date column' => ['birthday', '2026-02-31', false];
        yield 'text in a number column' => ['card', '0', true];
        yield 'not a number in a number column' => ['card', '0abc', false];
    }

    #[DataProvider('dates')]
    public function testDatesAndNumbersOfTheColumns(string $property, mixed $value, bool $exists): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->database->insert(new Guest('g', new Contact('1'), arrival: new \DateTimeImmutable('2026-07-01 10:00:00'), birthday: '2000-01-02'));
            self::assertSame($exists ? [] : ['The value is unknown.'], $this->errors($value, new Exists(Guest::class, $property)));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testADeletedValueCanBeUsedAgainWhenItsKeyLeavesItOut(): void
    {
        if (self::isMysql()) {
            self::markTestSkipped('MySQL and MariaDB have no partial index');
        }
        self::tables($this->database, __DIR__.'/../../Fixtures/AccountsPartial');
        $this->database->insert($voucher = new Voucher('v'));
        self::assertSame(['The value is taken.'], $this->errors('v', new Unique(Voucher::class, 'code')));
        $this->database->softDelete($voucher);
        self::assertSame([], $this->errors('v', new Unique(Voucher::class, 'code')));
    }

    public function testTheRuleUniqueReadsTheRowsOfTheKey(): void
    {
        $filtered = $this->database->filtered(new Only(Account::class, static fn (Account $a) => 'ada@example.com' !== $a->email));

        self::assertSame(['The value is taken.'], $this->errors('ada@example.com', new Unique(Account::class, 'email', db: $filtered)));
        self::assertSame(['The value is unknown.'], $this->errors('ada@example.com', new Exists(Account::class, 'email', $filtered)));
    }

    public function testTheRulesReadTheDatabaseGiven(): void
    {
        self::assertSame([], $this->errors('second@example.com', new Unique(Member::class, 'email', db: $this->database->forTenant(1))));
        self::assertSame(['The value is taken.'], $this->errors('second@example.com', new Unique(Member::class, 'email', db: $this->database->forTenant(2))));
        self::assertSame(['The value is unknown.'], $this->errors('second@example.com', new Exists(Member::class, 'email', $this->database->forTenant(1))));
    }

    /** A new session, with the cookie of a previous one. */
    private function guard(?string $cookie): SessionGuard
    {
        $request = Request::create('/');
        $session = new Store('test', new ArraySessionHandler(10));
        $guard = new SessionGuard('web', $this->provider(), $session, $request, hashKey: 'test');
        $guard->setCookieJar(new CookieJar());
        if (null !== $cookie) {
            $request->cookies->set($guard->getRecallerName(), $cookie);
        }

        return $guard;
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
