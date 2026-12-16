<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Laravel;

use App\User;
use Eyrie\Bridge\Laravel\Console\ClearCommand;
use Eyrie\Bridge\Laravel\Console\WarmCommand;
use Eyrie\Bridge\Laravel\EyrieServiceProvider;
use Eyrie\Database;
use Eyrie\Tests\Fixtures\WarmedQueries;
use Eyrie\Tests\TestCase;
use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class EyrieServiceProviderTest extends TestCase
{
    private const string QUERIES = __DIR__.'/../../Fixtures/WarmedQueries.php';
    private const string BROKEN = __DIR__.'/../../Fixtures/Untranslatable';

    private string $cachePath;

    public static function setUpBeforeClass(): void
    {
        self::isMysql() && self::database(); // its tables and rows
    }

    protected function setUp(): void
    {
        $this->cachePath = sys_get_temp_dir().'/eyrie-laravel-'.getmypid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cachePath);
    }

    public function testDatabaseComesFromTheLaravelConnection(): void
    {
        $app = $this->app([self::QUERIES]);
        $database = $app->make(Database::class);

        self::assertInstanceOf(Database::class, $database);
        self::assertSame(5, $database->from(User::class)->count());
        self::assertSame($database, $app->make('eyrie'), 'a singleton: one Database per worker with Octane');

        // the service opens a new connection when a worker loses its own
        $lost = $database->pdo;
        self::disconnect($database);
        self::assertSame(5, $database->from(User::class)->count());
        self::assertNotSame($lost, $database->pdo);
    }

    public function testWarmTranslatesTheQueriesAndClearRemovesThem(): void
    {
        $app = $this->app([self::QUERIES]);

        [$code, $output] = self::artisan($app, WarmCommand::class);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('7 query closure(s) translated to SQL', $output);
        self::assertCount(7, glob($this->cachePath.'/*.php') ?: []);

        self::assertSame(0, self::artisan($app, ClearCommand::class)[0]);
        self::assertSame([], glob($this->cachePath.'/*.php') ?: []);
    }

    public function testWarmReportsUntranslatableClosures(): void
    {
        [$code, $output] = self::artisan($this->app([self::BROKEN]), WarmCommand::class);

        self::assertSame(1, $code);
        self::assertStringContainsString('$u->fullName()', $output);
    }

    public function testMigrationCommandsAreAvailableInArtisan(): void
    {
        $app = $this->app([\dirname(__DIR__, 3).'/app', \dirname(__DIR__, 2).'/Fixtures/Schema/Ignored']);
        $artisan = new Artisan($app, $app->make(Dispatcher::class), 'test');
        $artisan->setContainerCommandLoader();

        self::assertTrue($artisan->has('eyrie:migrations:generate') && $artisan->has('eyrie:migrations:run') && $artisan->has('eyrie:migrations:status'));
        $tester = new CommandTester($artisan->find('eyrie:schema:check'));
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
    }

    public function testOptimizeRunsTheWarmup(): void
    {
        $this->app([self::QUERIES]);

        self::assertContains('eyrie:warm', ServiceProvider::$optimizeCommands);
        self::assertContains('eyrie:clear', ServiceProvider::$optimizeClearCommands);
    }

    public function testAnotherDriverIsRefused(): void
    {
        $this->expectExceptionMessage('Eyrie supports PostgreSQL, MySQL, MariaDB and SQLite');
        $this->app([self::QUERIES], ['driver' => 'sqlsrv'])->make(Database::class)->from(User::class)->count();
    }

    public function testASqliteConnection(): void
    {
        $app = $this->app([self::QUERIES], ['driver' => 'sqlite', 'database' => ':memory:']);
        self::assertSame(0, self::artisan($app, WarmCommand::class)[0]);
        $database = $app->make(Database::class);
        $database->createTables([\dirname(__DIR__, 3).'/app']);
        self::assertSame(0, $database->from(User::class)->count());
        new WarmedQueries($database)->adults(18);
        self::assertSame(0, $database->compiler->stats['compiled'], 'the closures were translated for SQLite');
    }

    /**
     * @param list<string>         $paths
     * @param array<string, mixed> $connection
     */
    private function app(array $paths, ?array $connection = null): Application
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'app' => ['debug' => false],
            'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => $connection ?? [
                'driver' => $server = self::isMariadb() ? 'mariadb' : (self::isMysql() ? 'mysql' : 'pgsql'), 'host' => self::isMysql() ? $server : 'db', 'port' => self::isMysql() ? '3306' : 5432, 'database' => 'eyrie',
                'username' => getenv('DB_USER') ?: 'eyrie', 'password' => getenv('DB_PASSWORD') ?: 'eyrie',
            ]]],
            'eyrie' => ['paths' => array_map(static fn (string $path) => (string) realpath($path), $paths), 'cache_path' => $this->cachePath, 'migrations' => $this->cachePath.'/migrations', 'ignored_tables' => ['ignored_*'], 'ignored_columns' => ['users.ignored_*']],
        ]));
        $app->register(EyrieServiceProvider::class);
        $app->boot();

        return $app;
    }

    /**
     * @param class-string<Command> $command
     *
     * @return array{int, string}
     */
    private static function artisan(Application $app, string $command): array
    {
        $instance = $app->make($command);
        $instance->setLaravel($app);
        $output = new BufferedOutput();

        return [$instance->run(new ArrayInput([]), $output), $output->fetch()];
    }
}
