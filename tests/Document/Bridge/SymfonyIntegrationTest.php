<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Bridge;

use Eyrie\Bridge\Symfony\Profiler\EyrieDataCollector;
use Eyrie\Bridge\Symfony\Profiler\QueryLog;
use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Eyrie\Tests\Document\DocumentTestCase;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Team;
use Eyrie\Tests\Document\Fixtures\Web\Editor;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SymfonyIntegrationTest extends DocumentTestCase
{
    private DocumentKernel $kernel;
    private DocumentStore $store;
    private Team $team;

    protected function setUp(): void
    {
        self::emptyDatabase();
        $this->kernel = new DocumentKernel(self::databaseUrl());
        $this->kernel->boot();
        $this->store = $this->service(DocumentStore::class);
        $this->team = new Team(1, 'Writers');
        $this->store->insert($this->team);
        $this->store->forTenant($this->team)->insert(
            new Editor('ada@example.com', password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4]), address: new Address('London')),
            new Editor('alan@example.com'),
        );
        $this->store->forTenant(2)->insert(new Editor('grace@example.com'));
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove([sys_get_temp_dir().'/eyrie-documents-'.getmypid(), sys_get_temp_dir().'/eyrie-documents-'.getmypid().'-debug']);
    }

    public function testAControllerReceivesTheDocumentOfTheRoute(): void
    {
        self::assertSame('ada@example.com', $this->get('/editors/'.$this->editor('ada@example.com')->id)->getContent());
        self::assertSame('alan@example.com', $this->get('/emails/alan@example.com')->getContent());
        self::assertSame('Writers', $this->get('/teams/ada@example.com/London')->getContent());
        foreach (['/editors/000000000000000000000000', '/editors/1', '/emails/nobody', '/emails/grace@example.com', '/teams/ada@example.com/Paris'] as $url) {
            try {
                $this->get($url);
                self::fail("$url was found");
            } catch (NotFoundHttpException) {
            }
        }
    }

    public function testAUserComesFromItsDocument(): void
    {
        $hash = $this->editor('ada@example.com')->password;
        self::assertSame('ada@example.com of Writers', $this->get('/profile', 'ada@example.com', 'secret')->getContent());
        self::assertSame(401, $this->get('/profile', 'ada@example.com', 'wrong')->getStatusCode());
        self::assertSame(401, $this->get('/profile', 'nobody@example.com', 'secret')->getStatusCode());

        $ada = $this->editor('ada@example.com');
        self::assertNotSame($hash, $ada->password, 'hashed again with the cost of the configuration');
        self::assertSame(1, $ada->version);
    }

    public function testTheValuesOfADocumentAreUnique(): void
    {
        $new = new Editor('ada@example.com');
        self::assertSame(['email: This value is already used.'], $this->violations($new));
        self::assertSame([], $this->violations(new Editor('grace@example.com')));

        $ada = $this->editor('ada@example.com');
        self::assertSame([], $this->violations($ada), 'a document keeps its own value');
        $this->store->allTenants()->softDelete($ada);
        self::assertSame(['email: This value is already used.'], $this->violations($new), 'the index holds the deleted documents');
    }

    public function testTheCommands(): void
    {
        $application = new Application($this->kernel);
        foreach ([
            ['eyrie:indexes:check', 1, 'Missing: editors: a unique index on team, email'],
            ['eyrie:indexes:create', 0, '1 index(es) created'],
            ['eyrie:indexes:check', 0, 'MongoDB has the indexes of the documents'],
            ['eyrie:lint', 0, '10 query closure(s) translated'],
        ] as [$command, $code, $expected]) {
            $tester = new CommandTester($application->find($command));
            self::assertSame($code, $tester->execute([]), $command);
            self::assertStringContainsString($expected, $tester->getDisplay());
        }
    }

    public function testCacheWarmupTranslatesTheQueries(): void
    {
        $directory = $this->kernel->getCacheDir().'/eyrie';
        new Filesystem()->remove($directory);
        new CommandTester(new Application($this->kernel)->find('cache:warmup'))->execute([]);

        self::assertCount(10, glob($directory.'/*.php') ?: []);
    }

    public function testTheProfilerShowsTheCommands(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new DocumentKernel(self::databaseUrl(), true);
        $this->kernel->boot();
        $this->service(DocumentStore::class)->from(Team::class)->where(static fn (Team $t) => 'Writers' === $t->name)->toList();

        $collector = new EyrieDataCollector($this->service(QueryLog::class), $this->service(Database::class), $this->service(DocumentStore::class));
        $collector->collect(new Request(), new Response());
        self::assertSame(1, $collector->getCount());
        self::assertStringContainsString('"aggregate" : "teams"', $collector->getQueries()[0]['sql']);
        self::assertSame(1, array_sum($collector->getCache()));
    }

    private function editor(string $email): Editor
    {
        return $this->store->allTenants()->from(Editor::class)->where(static fn (Editor $e) => $e->email === $email)->first() ?? self::fail("$email was not found");
    }

    private function get(string $url, ?string $user = null, ?string $password = null): Response
    {
        return $this->kernel->handle(Request::create($url, server: null === $user ? [] : ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $password]), catch: '/profile' === $url);
    }

    /** @return list<string> */
    private function violations(object $document): array
    {
        $violations = [];
        foreach ($this->service(ValidatorInterface::class, 'validator')->validate($document) as $violation) {
            $violations[] = $violation->getPropertyPath().': '.$violation->getMessage();
        }

        return $violations;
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
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
