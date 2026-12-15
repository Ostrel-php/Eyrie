<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use App\User;
use Eyrie\Bridge\Symfony\Profiler\EyrieDataCollector;
use Eyrie\Bridge\Symfony\Profiler\QueryLog;
use Eyrie\Database;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class EyrieBundleTest extends TestCase
{
    private const string QUERIES = __DIR__.'/../../Fixtures/WarmedQueries.php';
    private const string BROKEN = __DIR__.'/../../Fixtures/Untranslatable';

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(sys_get_temp_dir().'/eyrie-symfony-'.getmypid());
    }

    public function testDatabaseServiceRunsQueries(): void
    {
        $kernel = self::boot([self::QUERIES]);
        $database = $kernel->getContainer()->get(Database::class);

        self::assertInstanceOf(Database::class, $database);
        self::assertSame(5, $database->from(User::class)->count());
        self::assertSame($database, $kernel->getContainer()->get('eyrie'));

        // the service opens a new connection when a worker loses its own
        $lost = $database->pdo;
        try {
            $database->fetchAll('SELECT pg_terminate_backend(pg_backend_pid())', []);
        } catch (\PDOException) {
        }
        self::assertSame(5, $database->from(User::class)->count());
        self::assertNotSame($lost, $database->pdo);
    }

    public function testCacheWarmupTranslatesTheQueries(): void
    {
        $kernel = self::boot([self::QUERIES], debug: false);
        new CommandTester(new Application($kernel)->find('cache:warmup'))->execute([]);

        self::assertCount(5, glob($kernel->getCacheDir().'/eyrie/*.php') ?: [], 'the closures of WarmedQueries are compiled when the cache is warmed up');
    }

    public function testLintReportsUntranslatableClosures(): void
    {
        $tester = new CommandTester(new Application(self::boot([self::QUERIES, self::BROKEN]))->find('eyrie:lint'));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('1 query closure(s) cannot be translated to SQL', $tester->getDisplay());
        self::assertStringContainsString('$u->fullName()', $tester->getDisplay());
    }

    public function testProfilerCollectsTheStatements(): void
    {
        $container = self::boot([self::QUERIES])->getContainer();
        $database = $container->get(Database::class);
        self::assertInstanceOf(Database::class, $database);
        $database->from(User::class)->where(static fn (User $u) => $u->age > 30)->toList();

        $services = $container->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $services);
        $log = $services->get(QueryLog::class);
        self::assertInstanceOf(QueryLog::class, $log);
        $collector = new EyrieDataCollector($log, $database);
        $collector->collect(new Request(), new Response());

        self::assertSame(1, $collector->getCount());
        self::assertStringContainsString('WHERE (t0."age" > 30)', $collector->getQueries()[0]['sql']);
    }

    /** @param list<string> $paths */
    private static function boot(array $paths, bool $debug = true): TestKernel
    {
        $kernel = new TestKernel(array_map(static fn (string $path) => (string) realpath($path), $paths), $debug);
        $kernel->boot();

        return $kernel;
    }
}
