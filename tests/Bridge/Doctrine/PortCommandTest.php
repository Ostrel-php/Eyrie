<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Eyrie\Bridge\Doctrine\Port\PortCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** Converts a copy of `Fixtures/app`, a Git repository as the ones of the applications. */
final class PortCommandTest extends TestCase
{
    private const string APP = __DIR__.'/Fixtures/app';

    private static string $root;
    private static \Closure $autoload;

    public static function setUpBeforeClass(): void
    {
        exec('git --version 2>&1', $lines, $code);
        if (0 !== $code) {
            self::markTestSkipped('The images of FrankenPHP have no Git');
        }
        $vendor = \dirname(__DIR__, 3).'/vendor';
        self::$root = (string) realpath(sys_get_temp_dir()).'/eyrie-port-app-'.bin2hex(random_bytes(4));
        self::shell('cp -R '.escapeshellarg(self::APP).' '.escapeshellarg(self::$root));
        rename(self::$root.'/env', self::$root.'/.env');
        mkdir(self::$root.'/vendor/bin', recursive: true);
        symlink($vendor.'/phpstan', self::$root.'/vendor/phpstan');
        symlink($vendor.'/bin/rector', self::$root.'/vendor/bin/rector');
        file_put_contents(self::$root.'/vendor/autoload.php', \sprintf(<<<'PHP'
            <?php
            spl_autoload_register(static function (string $class): void {
                if (str_starts_with($class, 'Ported\\')) {
                    require __DIR__.'/../src/'.strtr(substr($class, 7), '\\', '/').'.php';
                }
            });

            return require %s;
            PHP, var_export($vendor.'/autoload.php', true)));
        file_put_contents(self::$root.'/.gitignore', "/vendor/\n/var/\n");
        self::git('init --quiet');
        self::git('add .');
        self::commit();
        self::$autoload = static function (string $class): void {
            if (str_starts_with($class, 'Ported\\')) {
                require self::$root.'/src/'.strtr(substr($class, 7), '\\', '/').'.php';
            }
        };
        spl_autoload_register(self::$autoload);
    }

    public static function tearDownAfterClass(): void
    {
        spl_autoload_unregister(self::$autoload);
        self::shell('rm -rf '.escapeshellarg(self::$root));
    }

    protected function tearDown(): void
    {
        self::git('checkout --quiet .');
    }

    public function testTheAnalysisChangesNothing(): void
    {
        [$code, $printed] = self::port('analyse');

        self::assertSame(Command::SUCCESS, $code, $printed);
        self::assertSame('', self::git('status --porcelain'));
        self::assertStringContainsString('6 parts of the code can be converted', $printed);
        self::assertStringContainsString('native SQL', $printed);
    }

    public function testTheApplicationIsConverted(): void
    {
        [$code, $printed] = self::port('convert');

        self::assertSame(Command::SUCCESS, $code, $printed);
        $left = <<<'TEXT'
            src/Articles.php
                79  native SQL: see fromSql(), fetchAll() and execute() of Eyrie\Database
                13  Doctrine\ORM\EntityManagerInterface

            config/packages/doctrine.yaml
                 1  the configuration of Doctrine, to remove with its packages

            config/packages/security.yaml
                 4  the provider "entity" is named "eyrie", with the same class and property

            config/packages/validator.yaml
                 3  a relation that is not loaded is null for the validator, which refuses it: add #[Assert\DisableAutoMapping] to the relations of the entities

            6 parts of the code converted, with the original in a comment, 5 left to handle or to check.
            TEXT;
        self::assertStringContainsString("entities of 2 files...\n\n$left", $printed);
        foreach (['ArticleRepository', 'Articles', 'Entity/Article', 'Entity/Writer'] as $file) {
            if (false !== getenv('UPDATE_PORT')) {
                copy(self::$root."/src/$file.php", self::APP.'/converted/'.basename($file).'.txt');
            }
            // some versions of Rector remove the empty line after the imports
            $code = static fn (string $path) => preg_replace('/^(use .*;\n)\n+(?!use )/m', '$1', (string) file_get_contents($path));
            self::assertSame($code(self::APP.'/converted/'.basename($file).'.txt'), $code(self::$root."/src/$file.php"));
        }

        // the report of the converted code is the same, from the program itself
        exec('cd '.escapeshellarg(self::$root).' && '.escapeshellarg(\PHP_BINARY).' -d display_errors=0 '.escapeshellarg(\dirname(__DIR__, 3).'/bin/eyrie-port').' report', $lines, $status);
        self::assertSame(0, $status);
        self::assertStringContainsString(trim(implode("\n", $lines)), $printed);
    }

    public function testTheChangesThatAreNotCommittedAreKept(): void
    {
        file_put_contents(self::$root.'/src/Articles.php', "\n// changed\n", \FILE_APPEND);
        $before = self::git('diff');
        [$code, $printed] = self::port('convert');

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Some changes are not committed', $printed);
        self::assertSame($before, self::git('diff'));
    }

    public function testTheFilesThatGitDoesNotKnowAreKept(): void
    {
        $file = self::$root.'/src/Draft.php';
        copy(self::$root.'/src/ArticleRepository.php', $file);
        try {
            [$code, $printed] = self::port('convert');
            self::assertSame(Command::FAILURE, $code);
            self::assertStringContainsString('Git does not know some of the files to convert', $printed);
            self::assertStringContainsString('src/Draft.php', $printed);
            self::assertFileEquals(self::$root.'/src/ArticleRepository.php', $file);
            self::assertSame('', self::git('diff'));
        } finally {
            unlink($file);
        }
    }

    /** The code of some packages is at the root of the project. */
    public function testTheDependenciesAreNotRead(): void
    {
        $file = self::$root.'/vendor/Package.php';
        file_put_contents($file, "<?php\n\n// TODO eyrie: not the code of the project\n");
        try {
            [$code, $printed] = self::port('report', ['paths' => ['.']]);
            self::assertSame(Command::SUCCESS, $code, $printed);
            self::assertStringNotContainsString('Package.php', $printed);
            self::assertStringContainsString('src/Articles.php', $printed);

            [$code, $printed] = self::port('analyse', ['paths' => ['./']]);
            self::assertSame(Command::SUCCESS, $code, $printed);
            self::assertStringContainsString('6 parts of the code can be converted', $printed);
        } finally {
            unlink($file);
        }
    }

    public function testTheDatabaseMustBeKnown(): void
    {
        file_put_contents(self::$root.'/.env', '');
        [$code, $printed] = self::port('analyse');
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Which database does the application use?', $printed);

        [$code] = self::port('analyse', ['--database' => 'postgresql']);
        self::assertSame(Command::SUCCESS, $code);
    }

    public function testTheDirectoriesMustExist(): void
    {
        [$code, $printed] = self::port('report', ['paths' => ['lib']]);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('/lib does not exist', $printed);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{int, string}
     */
    private static function port(string $mode, array $input = []): array
    {
        $tester = new CommandTester(new PortCommand($mode, self::$root));
        $code = $tester->execute($input, ['decorated' => false]);

        return [$code, $tester->getDisplay(true)];
    }

    private static function commit(): void
    {
        self::git('-c user.name=test -c user.email=test@example.com -c commit.gpgsign=false commit --quiet --message=app');
    }

    private static function git(string $arguments): string
    {
        return self::shell('git -C '.escapeshellarg(self::$root).' '.$arguments);
    }

    private static function shell(string $command): string
    {
        exec($command.' 2>&1', $lines, $code);
        self::assertSame(0, $code, implode("\n", $lines));

        return implode("\n", $lines);
    }
}
