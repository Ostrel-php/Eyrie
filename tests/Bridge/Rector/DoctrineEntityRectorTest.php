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
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\TestCase;

/** Runs Rector itself: its classes replace the ones of PHP-Parser, which the other tests use. */
final class DoctrineEntityRectorTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures/Doctrine';

    private string $doctrine;
    private string $eyrie;

    protected function setUp(): void
    {
        $this->doctrine = sys_get_temp_dir().'/eyrie-doctrine-'.bin2hex(random_bytes(4));
        $this->eyrie = $this->doctrine.'-converted';
        array_map(mkdir(...), [$this->doctrine, $this->eyrie]);
        copy(self::FIXTURES.'/before.txt', $this->doctrine.'/Entities.php');
        // both are loaded by a test
        file_put_contents($this->eyrie.'/Entities.php', str_replace('Rector\Doctrine;', 'Rector\Converted;', (string) file_get_contents(self::FIXTURES.'/before.txt')));
        $command = implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, 'vendor/bin/rector', 'process', $this->eyrie, '--config='.__DIR__.'/doctrine.php', '--clear-cache', '--no-progress-bar'])).' 2>&1';
        exec($command, $output);
        exec($command.' --dry-run', $output, $code);
        self::assertSame(0, $code, 'the converted entities stay the same: '.implode("\n", $output));
    }

    protected function tearDown(): void
    {
        foreach ([$this->doctrine, $this->eyrie] as $directory) {
            unlink($directory.'/Entities.php');
            rmdir($directory);
        }
    }

    public function testTheEntitiesAreConverted(): void
    {
        self::assertStringEqualsFile(self::FIXTURES.'/after.txt', (string) file_get_contents($this->eyrie.'/Entities.php'));
    }

    public function testTheTablesOfDoctrineAreTheOnesOfTheEntities(): void
    {
        if (false === $dsn = getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $database = self::db(new \PDO($dsn, getenv('DB_USER') ?: null, getenv('DB_PASSWORD') ?: null));
        require_once $this->eyrie.'/Entities.php';
        $database->pdo->exec('DROP SCHEMA IF EXISTS doctrine CASCADE; CREATE SCHEMA doctrine; SET search_path TO doctrine');
        try {
            foreach ($this->doctrineSchema() as $sql) {
                $database->pdo->exec($sql);
            }
            $migrations = new Migrations($database, $this->eyrie.'/migrations', [$this->eyrie]);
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

    /** @return list<string> */
    private function doctrineSchema(): array
    {
        require_once $this->doctrine.'/Entities.php';
        $config = ORMSetup::createAttributeMetadataConfig([$this->doctrine], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);
        parse_str(str_replace(['pgsql:', ';'], ['', '&'], (string) getenv('DB_DSN')), $server);
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_pgsql', 'user' => (string) getenv('DB_USER'), 'password' => (string) getenv('DB_PASSWORD'), ...$server]), $config); // @phpstan-ignore argument.type

        return new SchemaTool($manager)->getCreateSchemaSql($manager->getMetadataFactory()->getAllMetadata());
    }
}
