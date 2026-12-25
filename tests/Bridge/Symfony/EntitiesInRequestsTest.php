<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\Security\EntityUserProvider;
use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Tests\Fixtures\Accounts\Account;
use Eyrie\Tests\Fixtures\Accounts\Member;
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
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Entities in the controllers, the validation and the authentication of Symfony (ADR 0032). */
final class EntitiesInRequestsTest extends TestCase
{
    private WebKernel $kernel;
    private Database $database;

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
        $this->database->forTenant(1)->insert(new Member('shared@example.com'));
        $this->database->forTenant(2)->insert(new Member('shared@example.com'), new Member('second@example.com'));
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
        $this->kernel->shutdown();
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
        yield 'tenant of the request' => ['/members/1?shop=1', 'shared@example.com'];
        yield 'tenant of another request' => ['/members/3?shop=2', 'second@example.com'];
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

    public function testTheMappingNamesProperties(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[MapEntity] maps the route to '.Account::class.'::$number, which is not a property stored in a column');
        $this->get('/wrong/1');
    }

    public function testAUsedValueIsAViolation(): void
    {
        self::assertSame(['email: This value is already used.'], $this->violations(new Account('ada@example.com')));
        self::assertSame(['nickname: "ada" is taken.'], $this->violations(new Account('new@example.com', nickname: 'ada')));
        self::assertSame([], $this->violations(new Account('new@example.com', nickname: 'ada', level: 2)), 'the values are unique together');
        self::assertSame([], $this->violations(new Account('new@example.com')), 'a null is not compared');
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
        $ada = $provider->loadUserByIdentifier('ada@example.com');
        $this->database->from(Account::class)->where(static fn (Account $a) => 'ada@example.com' === $a->email)->update(static fn (Account $a) => ['email' => 'countess@example.com']);

        self::assertSame('countess@example.com', $provider->refreshUser($ada)->getUserIdentifier());
        self::assertTrue($provider->supportsClass(Account::class));
        self::assertFalse($provider->supportsClass(Member::class));

        $this->database->delete($ada);
        $this->expectException(UserNotFoundException::class);
        $provider->refreshUser($ada);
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
    private function violations(object $entity, int $shop = 0): array
    {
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
