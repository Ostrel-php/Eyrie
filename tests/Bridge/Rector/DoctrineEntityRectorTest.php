<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Rector;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Eyrie\Database;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\TestCase;

/** Runs Rector itself: its classes replace the ones of PHP-Parser, which the other tests use. */
final class DoctrineEntityRectorTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures/Doctrine';

    private static string $doctrine;
    private static string $eyrie;

    public static function setUpBeforeClass(): void
    {
        self::$doctrine = sys_get_temp_dir().'/eyrie-doctrine-'.bin2hex(random_bytes(4));
        self::$eyrie = self::$doctrine.'-converted';
        array_map(mkdir(...), [self::$doctrine, self::$eyrie]);
        copy(self::FIXTURES.'/before.txt', self::$doctrine.'/Entities.php');
        // both are loaded by a test
        file_put_contents(self::$eyrie.'/Entities.php', str_replace('Rector\Doctrine;', 'Rector\Converted;', (string) file_get_contents(self::FIXTURES.'/before.txt')));
        $command = implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, 'vendor/bin/rector', 'process', self::$eyrie, '--config='.__DIR__.'/doctrine.php', '--clear-cache', '--no-progress-bar'])).' 2>&1';
        exec($command, $output);
        exec($command.' --dry-run', $output, $code);
        self::assertSame(0, $code, 'the converted entities stay the same: '.implode("\n", $output));
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$doctrine, self::$eyrie] as $directory) {
            unlink($directory.'/Entities.php');
            rmdir($directory);
        }
        parent::tearDownAfterClass();
    }

    public function testTheEntitiesAreConverted(): void
    {
        self::assertStringEqualsFile(self::FIXTURES.'/after.txt', (string) file_get_contents(self::$eyrie.'/Entities.php'));
    }

    public function testTheTablesOfDoctrineAreTheOnesOfTheEntities(): void
    {
        self::needsPostgres();
        $database = self::database();
        require_once self::$eyrie.'/Entities.php';
        $database->pdo->exec('DROP SCHEMA IF EXISTS doctrine CASCADE; CREATE SCHEMA doctrine; SET search_path TO doctrine');
        try {
            parse_str(str_replace(['pgsql:', ';'], ['', '&'], (string) getenv('DB_DSN')), $server);
            foreach ($this->doctrineSchema(['driver' => 'pdo_pgsql', 'user' => (string) getenv('DB_USER'), 'password' => (string) getenv('DB_PASSWORD'), ...$server]) as $sql) {
                $database->pdo->exec($sql);
            }
            $migrations = new Migrations($database, self::$eyrie.'/migrations', [self::$eyrie]);
            self::assertSame([
                // the hash that ends its name tells Eyrie what an index with options is
                'CREATE INDEX "articles_author_id_53110950" ON "articles" ("author_id") WHERE (published_at IS NOT NULL);',
                // Doctrine reads the sequence itself
                'ALTER TABLE "invoice" ALTER COLUMN "number" SET DEFAULT nextval(\'invoice_number\');',
                // no equivalent: its Doctrine attribute is left
                "-- \"setting\".\"values\" is a TEXT: check that its values can be converted.\n-- ALTER TABLE \"setting\" ALTER COLUMN \"values\" TYPE JSONB USING \"values\"::JSONB;",
            ], $migrations->check());

            $database->pdo->exec(<<<'SQL'
                INSERT INTO writer (email, roles, name, home_street, home_zip, home_country, work_street, work_zip, work_country, created_at, updated_at)
                VALUES ('ada@example.com', '["admin"]', 'Ada', 'Main street', '75001', 'FR', 'High street', 'E1', 'GB', '2026-12-16 10:00:00', NULL);
                INSERT INTO articles (slug, version, title, status, published_at, author_id, created_at) VALUES ('eyrie', 1, 'Eyrie', 'published', '2026-12-16 10:00:00+00', 1, '2026-12-16 09:00:00');
                INSERT INTO articles (slug, version, title, author_id, checked_by, answers_id, created_at) VALUES ('nest', 3, 'Nest', 1, 1, 1, '2026-12-16 09:30:00');
                INSERT INTO profile (user_id, born_on) VALUES (1, '1815-12-10');
                SQL);
            foreach (['User' => 'writer', 'Article' => 'articles', 'Profile' => 'profile'] as $class => $table) {
                $rows = static fn (): array => $database->fetchAll("SELECT to_jsonb(t) - 'version' FROM $table t ORDER BY 1", []);
                $before = $rows();
                $entities = $database->from('Eyrie\Tests\Bridge\Rector\Converted\\'.$class)->toList(); // @phpstan-ignore argument.type
                self::assertCount(\count($before), $entities);
                array_map($database->update(...), $entities);
                self::assertSame($before, $rows());
            }
        } finally {
            $database->pdo->exec('DROP SCHEMA doctrine CASCADE');
        }
    }

    public function testTheSqliteTablesOfDoctrineBecomeTheOnesOfTheEntities(): void
    {
        $database = new Database(new \PDO('sqlite::memory:'), self::cacheDir());
        require_once self::$eyrie.'/Entities.php';
        foreach ($this->doctrineSchema(['driver' => 'pdo_sqlite', 'memory' => true]) as $sql) {
            $database->pdo->exec($sql);
        }
        $database->pdo->exec(<<<'SQL'
            INSERT INTO writer (email, roles, name, home_street, home_zip, home_country, work_street, work_zip, work_country, created_at)
            VALUES ('ada@example.com', '["admin"]', 'Ada', 'Main street', '75001', 'FR', 'High street', 'E1', 'GB', '2026-12-16 10:00:00');
            INSERT INTO articles (slug, version, title, status, published_at, author_id, created_at) VALUES ('eyrie', 1, 'Eyrie', 'published', '2026-12-16 10:00:00', 1, '2026-12-16 09:00:00');
            SQL);
        $directory = self::$eyrie.'/migrations';
        try {
            $migrations = new Migrations($database, $directory, [self::$eyrie]);
            self::assertStringNotContainsString("\n-- CREATE", (string) file_get_contents((string) $migrations->generate('from_doctrine')), 'nothing is left to the developer');
            $migrations->run();
            self::assertSame([], $migrations->check());
            self::assertSame([['eyrie', '2026-12-16 10:00:00.000000+00:00', '2026-12-16 09:00:00.000000', 1]], $database->fetchAll('SELECT slug, published_at, created_at, author_id FROM articles', []));
            foreach (['User' => 'writer', 'Article' => 'articles'] as $class => $table) {
                $before = $database->fetchAll("SELECT * FROM $table", []);
                $entities = $database->from('Eyrie\Tests\Bridge\Rector\Converted\\'.$class)->toList(); // @phpstan-ignore argument.type
                self::assertCount(1, $entities);
                $database->update(...$entities);
                self::assertSame(array_replace($before[0], 'articles' === $table ? [array_search('version', array_column($database->fetchAll("SELECT name FROM pragma_table_info('articles')", []), 0), true) => 2] : []), $database->fetchAll("SELECT * FROM $table", [])[0]);
            }
        } finally {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            @rmdir($directory);
        }
    }

    /**
     * @param array<mixed> $connection
     *
     * @return list<string>
     */
    private function doctrineSchema(array $connection): array
    {
        require_once self::$doctrine.'/Entities.php';
        $config = ORMSetup::createAttributeMetadataConfig([self::$doctrine], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);
        $manager = new EntityManager(DriverManager::getConnection($connection), $config); // @phpstan-ignore argument.type

        $classes = $manager->getMetadataFactory()->getAllMetadata();
        foreach ($classes as $class) {
            if ('pdo_sqlite' === $connection['driver'] && $class->isIdGeneratorSequence()) { // Doctrine refuses it on SQLite
                $class->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_IDENTITY);
            }
        }

        return new SchemaTool($manager)->getCreateSchemaSql($classes);
    }
}
