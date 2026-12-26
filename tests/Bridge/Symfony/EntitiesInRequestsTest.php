<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\Security\EntityUserProvider;
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Tests\Fixtures\Accounts\Account;
use Eyrie\Tests\Fixtures\Accounts\Badge;
use Eyrie\Tests\Fixtures\Accounts\Client;
use Eyrie\Tests\Fixtures\Accounts\Contact;
use Eyrie\Tests\Fixtures\Accounts\Guest;
use Eyrie\Tests\Fixtures\Accounts\Member;
use Eyrie\Tests\Fixtures\Accounts\Seat;
use Eyrie\Tests\Fixtures\Accounts\Shop;
use Eyrie\Tests\Fixtures\Filters\Only;
use Eyrie\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Entities in the controllers, the validation and the authentication of Symfony (ADR 0032). */
final class EntitiesInRequestsTest extends TestCase
{
    private WebKernel $kernel;
    private Database $database;
    private ?Database $shop = null;

    protected function setUp(): void
    {
        $this->kernel = new WebKernel(self::url());
        $this->kernel->boot();
        $this->database = $this->service(Database::class);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/../../Fixtures/Accounts');
        $this->database->insert(
            new Account('ada@example.com', password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4]), 'ada'),
            new Account('alan@example.com', nickname: 'alan'),
        );
        [$ada, $alan] = [$this->account('ada@example.com'), $this->account('alan@example.com')];
        $this->database->insert(new Badge($ada, 'first'), new Badge($ada, 'second'), $deleted = new Badge($ada, 'deleted'), new Seat($alan, 7, 'library'), $shop = new Shop('first'), new Shop('second'));
        $this->database->softDelete($deleted);
        $this->database->forTenant($shop)->insert(new Client(5, 'client@example.com', 'hash'));
        $this->database->forTenant(1)->insert(new Member('shared@example.com'));
        $this->database->forTenant(2)->insert(new Member('shared@example.com'), new Member('second@example.com'));
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
        $this->kernel->shutdown();
        unset($this->database, $this->shop, $this->kernel); // closes the connection: PHPUnit keeps the test
    }

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(sys_get_temp_dir().'/eyrie-symfony-'.getmypid());
    }

    /** @return iterable<string, array{string, string}> */
    public static function found(): iterable
    {
        yield 'attribute id' => ['/accounts/1', 'ada@example.com'];
        yield 'attribute named as the argument' => ['/named/2', 'alan@example.com'];
        yield 'attribute given' => ['/given/2', 'alan@example.com'];
        yield 'mapping' => ['/emails/alan@example.com', '2'];
        yield 'nullable argument' => ['/optional/1', 'ada@example.com'];
        yield 'nullable argument, missing entity' => ['/optional/99', 'nobody'];
        yield 'property named by the route' => ['/slugs/alan@example.com', 'alan@example.com'];
        yield 'property after the argument' => ['/renamed/alan@example.com', 'alan@example.com'];
        yield 'two properties' => ['/both/alan/1', 'alan@example.com'];
        yield 'primary key with a relation' => ['/accounts/2/seats/7', 'library'];
        yield 'parameter decoded by a listener' => ['/accounts/x1', 'ada@example.com'];
        yield 'argument of the query string' => ['/sources/1', 'no filter'];
        yield 'disabled' => ['/disabled/1', 'left to the others'];
        yield 'resolver of the application' => ['/shops/1', 'of the application'];
        yield 'tenant of the request' => ['/members/1?shop=1', 'shared@example.com'];
        yield 'tenant of another request' => ['/members/3?shop=2', 'second@example.com'];
    }

    public function testAControllerReceivesTheRelationsThatItAsksFor(): void
    {
        $this->database->execute("UPDATE bridge_badges SET token = '018f2c5e-0000-7000-8000-000000000001' WHERE label = 'first'", []);
        self::assertSame('ada@example.com', $this->get('/badges/018f2c5e-0000-7000-8000-000000000001/owner')->getContent());
    }

    #[DataProvider('found')]
    public function testAControllerReceivesTheEntityOfTheRoute(string $url, string $content): void
    {
        self::assertSame($content, $this->get($url)->getContent());
    }

    /** @return iterable<string, array{string, string}> */
    public static function missing(): iterable
    {
        yield 'unknown id' => ['/accounts/99', Account::class.' not found.'];
        yield 'not an id' => ['/accounts/1abc', Account::class.' not found.'];
        yield 'a slug that looks like an id' => ['/slugs/2', Account::class.' not found.'];
        yield 'not a uuid' => ['/badges/abc', Badge::class.' not found.'];
        yield 'invalid text' => ['/slugs/ada@example.com%00x', Account::class.' not found.'];
        yield 'too large for the column' => ['/accounts/99999999999', Account::class.' not found.'];
        yield 'message' => ['/given/99', 'No such account.'];
        yield 'entity of another tenant' => ['/members/1?shop=2', Member::class.' not found.'];
    }

    #[DataProvider('missing')]
    public function testAMissingEntityIsNotFound(string $url, string $message): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage($message);
        $this->get($url);
    }

    public function testTheDatabaseOfARequestIsNotKept(): void
    {
        self::assertSame('shared@example.com', $this->get('/members/1?shop=1')->getContent());

        $this->expectException(NotFoundHttpException::class);
        $this->get('/members/1?shop=2');
    }

    public function testAPrimaryKeyOfSeveralColumnsNeedsAMapping(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The primary key of '.Seat::class.' has several columns: map the route to its properties');
        $this->get('/seats/1');
    }

    public function testTheMappingNamesProperties(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The route is mapped to '.Account::class.'::$number, which is not a property stored in a column');
        $this->get('/wrong/1');
    }

    public function testAUsedValueIsAViolation(): void
    {
        self::assertSame(['email: This value is already used.'], $this->violations(new Account('ada@example.com')));
        self::assertSame(['nickname: "ada" is taken.'], $this->violations(new Account('new@example.com', nickname: 'ada')));
        self::assertSame([], $this->violations(new Account('new@example.com', nickname: 'ada', level: 2)), 'the values are unique together');
        self::assertSame([], $this->violations(new Account('new@example.com')), 'a null is not compared');
    }

    public function testARelationThatIsNotLoadedIsCompared(): void
    {
        $badge = $this->database->from(Badge::class)->where(static fn (Badge $b) => 'second' === $b->label)->first() ?? self::fail();
        self::assertSame([], $this->violations($badge));

        $badge->label = 'first';
        self::assertSame(['label: This value is already used.'], $this->violations($badge));

        $badge->label = 'deleted';
        self::assertSame(['label: This value is already used.'], $this->violations($badge), 'the unique key still holds the deleted row');
        self::assertSame([], $this->violations(new Badge($this->account('alan@example.com'), 'first')));
    }

    public function testAPropertyOfAValueObjectIsCompared(): void
    {
        $this->database->insert(new Guest('first', new Contact('123')));

        self::assertSame(['contact: This value is already used.'], $this->violations(new Guest('second', new Contact('123'))));
        self::assertSame([], $this->violations(new Guest('second', new Contact('456'))));
    }

    public function testTheFiltersDoNotHideAUsedValue(): void
    {
        $this->shop = $this->database->filtered(new Only(Account::class, static fn (Account $a) => 'ada@example.com' !== $a->email));

        self::assertSame(['email: This value is already used.'], $this->violations(new Account('ada@example.com')));
    }

    public function testAValueIsUniqueAmongAllTheTenants(): void
    {
        self::assertSame(['email: This value is already used.'], $this->violations(new Client(9, 'client@example.com'), shop: 2));
    }

    public function testANullIsComparedWhenItIsNotIgnored(): void
    {
        $this->database->insert(new Account('without@example.com'));
        $account = new Account('new@example.com');
        $violations = $this->validate($account, new UniqueEntity(['nickname'], ignoreNull: false));

        self::assertSame(['nickname: This value is already used.'], $violations);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidFields(): iterable
    {
        yield 'unknown property' => [['emial'], 'names $emial, which is not a property stored in its table'];
        yield 'primary key' => [['id', 'email'], 'cannot check the whole primary key'];
        yield 'nothing' => [[], 'needs at least one property'];
    }

    /** @param list<string> $fields */
    #[DataProvider('invalidFields')]
    public function testAWrongConstraintIsReported(array $fields, string $message): void
    {
        $this->expectException(ConstraintDefinitionException::class);
        $this->expectExceptionMessage($message);
        $this->validate(new Account('new@example.com'), new UniqueEntity($fields)); // @phpstan-ignore argument.type
    }

    public function testAnEntityMayKeepItsValues(): void
    {
        $ada = $this->account('ada@example.com');
        self::assertSame([], $this->violations($ada));

        $ada->email = 'alan@example.com';
        self::assertSame(['email: This value is already used.'], $this->violations($ada));
    }

    public function testAValueIsUniqueInTheTenantOfTheRequest(): void
    {
        self::assertSame([], $this->violations(new Member('second@example.com'), shop: 1));
        self::assertSame(['email: This value is already used.'], $this->violations(new Member('second@example.com'), shop: 2));
    }

    public function testTheUserIsAuthenticatedAndItsPasswordHashedAgain(): void
    {
        $hash = $this->account('ada@example.com')->password;

        self::assertSame(401, $this->get('/profile')->getStatusCode());
        self::assertSame(401, $this->get('/profile', 'ada@example.com', 'wrong')->getStatusCode());
        self::assertSame(401, $this->get('/profile', 'unknown@example.com', 'secret')->getStatusCode());
        self::assertSame($hash, $this->account('ada@example.com')->password);

        self::assertSame('ada@example.com', $this->get('/profile', 'ada@example.com', 'secret')->getContent());
        $upgraded = $this->account('ada@example.com')->password;
        self::assertNotSame($hash, $upgraded);
        self::assertTrue(password_verify('secret', $upgraded));
        self::assertSame(5, password_get_info($upgraded)['options']['cost'] ?? null, 'the cost of the configuration');
    }

    public function testTheUserOfTheSessionIsReadAgain(): void
    {
        $provider = new EntityUserProvider($this->database, Account::class, 'email');
        $this->database->insert(new Account('countess'));
        $ada = $provider->loadUserByIdentifier('countess');
        $this->database->from(Account::class)->where(static fn (Account $a) => 'countess' === $a->email)->update(static fn (Account $a) => ['email' => 'countess@example.com']);

        self::assertSame('countess@example.com', $provider->refreshUser($ada)->getUserIdentifier());
        self::assertTrue($provider->supportsClass(Account::class));
        self::assertFalse($provider->supportsClass(Member::class));

        $this->database->delete($ada);
        $this->expectException(UserNotFoundException::class);
        $provider->refreshUser($ada);
    }

    public function testTheTenantOfTheUserIsLoaded(): void
    {
        $provider = new EntityUserProvider($this->database, Client::class, 'email', 'password');
        $client = $provider->loadUserByIdentifier('client@example.com');
        self::assertSame('first', $client->shop->name);
        self::assertSame('first', $provider->refreshUser($client)->shop->name);
        self::assertSame(1, $this->database->forTenant($client->shop)->from(Client::class)->count());
    }

    public function testAPasswordHashedAgainIsWrittenAlone(): void
    {
        $provider = new EntityUserProvider($this->database, Client::class, 'email', 'password');
        [$phone, $laptop] = [$provider->loadUserByIdentifier('client@example.com'), $provider->loadUserByIdentifier('client@example.com')];
        $phone->number = 99;
        $provider->upgradePassword($phone, 'phone');
        $provider->upgradePassword($laptop, 'laptop');

        $client = $provider->loadUserByIdentifier('client@example.com');
        self::assertSame(['laptop', 5, 1], [$client->password, $client->number, $client->version], 'neither the version nor the other changes');

        new EntityUserProvider($this->database, Client::class, 'email')->upgradePassword($phone, 'ignored');
        self::assertSame('laptop', $provider->loadUserByIdentifier('client@example.com')->password);
    }

    public function testAReadonlyPasswordKeepsItsHash(): void
    {
        $this->database->insert(new Guest('g', new Contact('1'), 'previous'));
        $provider = new EntityUserProvider($this->database, Guest::class, 'code', 'password');
        $provider->upgradePassword($provider->loadUserByIdentifier('g'), 'new');

        self::assertSame('previous', $provider->loadUserByIdentifier('g')->password, 'the session holds it');
    }

    public function testAPasswordInAValueObjectIsReported(): void
    {
        $this->expectException(LogicException::class);
        new EntityUserProvider($this->database, Guest::class, 'code', 'contact.phone');
    }

    public function testAnIdentifierHasASingleForm(): void
    {
        $provider = new EntityUserProvider($this->database, Client::class, 'number');
        self::assertSame(5, $provider->loadUserByIdentifier('5')->number);

        $this->expectException(UserNotFoundException::class);
        $provider->loadUserByIdentifier('05');
    }

    public function testAWrongPasswordPropertyIsReported(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names '.Account::class.'::$hash, which is not a property stored in a column');
        new EntityUserProvider($this->database, Account::class, 'email', 'hash');
    }

    public function testASessionWithoutPrimaryKeyIsReported(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The '.Account::class.' of the session has no $id');
        new EntityUserProvider($this->database, Account::class, 'email')->refreshUser(new Account('ada@example.com'));
    }

    public function testAnotherClassOfUserIsRefused(): void
    {
        $this->expectException(UnsupportedUserException::class);
        new EntityUserProvider($this->database, Account::class, 'email')->refreshUser(new InMemoryUser('ada', null));
    }

    public function testAnIdentifierSharedByTwoTenantsIsRefused(): void
    {
        $provider = new EntityUserProvider($this->database, Member::class, 'email');
        self::assertSame('second@example.com', $provider->loadUserByIdentifier('second@example.com')->getUserIdentifier());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Several '.Member::class.' have the same $email');
        $provider->loadUserByIdentifier('shared@example.com');
    }

    private function get(string $url, ?string $user = null, ?string $password = null): Response
    {
        return $this->kernel->handle(Request::create($url, server: null === $user ? [] : ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $password]), catch: str_starts_with($url, '/profile'));
    }

    /** @return list<string> */
    private function validate(object $entity, UniqueEntity $constraint): array
    {
        return array_map(static fn (ConstraintViolationInterface $violation) => $violation->getPropertyPath().': '.$violation->getMessage(), iterator_to_array($this->service(ValidatorInterface::class, 'validator')->validate($entity, $constraint), false));
    }

    /** @return list<string> */
    private function violations(object $entity, int $shop = 0): array
    {
        $this->service(ShopDatabase::class)->given = $this->shop;
        $requests = $this->service(RequestStack::class, 'request_stack');
        $requests->push(Request::create("/?shop=$shop"));
        try {
            $violations = [];
            foreach ($this->service(ValidatorInterface::class, 'validator')->validate($entity) as $violation) {
                $violations[] = $violation->getPropertyPath().': '.$violation->getMessage();
            }

            return $violations;
        } finally {
            $requests->pop();
        }
    }

    private function account(string $email): Account
    {
        return $this->database->from(Account::class)->where(static fn (Account $a) => $a->email === $email)->first() ?? self::fail("No account $email");
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class, ?string $id = null): object
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $container);
        $service = $container->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
