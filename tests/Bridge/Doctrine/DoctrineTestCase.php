<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Eyrie\Database;
use Eyrie\Tests\TestCase;

/** The same tables, read by Doctrine and by Eyrie. */
abstract class DoctrineTestCase extends TestCase
{
    protected static Database $database;
    protected static EntityManager $doctrine;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/Fixtures/doctrine.php';
        require_once __DIR__.'/Fixtures/eyrie.php';
        self::$database = self::database(seeded: false);
        if (self::isPostgres()) {
            self::$database->pdo->exec('DROP SCHEMA IF EXISTS port CASCADE; CREATE SCHEMA port; SET search_path TO port');
        }
        self::tables(self::$database, __DIR__.'/Fixtures/eyrie.php');
        self::rows(self::$database);
        foreach (self::isPostgres() ? ['port_writers', 'port_articles', 'port_comments', 'port_tags'] : [] as $table) {
            self::$database->pdo->exec("SELECT setval(pg_get_serial_sequence('$table', 'id'), 100)");
        }

        $configuration = new Configuration();
        $configuration->setMetadataDriverImpl(new AttributeDriver([]));
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $configuration->enableNativeLazyObjects(true);
        self::$doctrine = new EntityManager(DriverManager::getConnection(['driverClass' => PdoDriver::class, 'driverOptions' => [self::$database->pdo]], $configuration), $configuration);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::isPostgres()) {
            self::$database->pdo->exec('DROP SCHEMA port CASCADE');
        } elseif (self::isMysql()) {
            self::$database->pdo->exec('SET SESSION foreign_key_checks = 0; DROP TABLE port_article_tags, port_comments, port_articles, port_tags, port_writers; SET SESSION foreign_key_checks = 1');
        }
        parent::tearDownAfterClass();
    }

    private static function rows(Database $database): void
    {
        $rows = [
            'port_writers (id, name, email, age, active, city_name, city_zip)' => [
                [1, 'Ada', 'ada@example.com', 36, true, 'London', 'W1'], [2, 'Bob', null, null, true, 'Paris', null],
                [3, 'Cid', 'cid@example.org', 17, false, 'London', null], [4, 'Dee_x', 'dee@example.com', 52, true, 'Rome', '00100'],
            ],
            'port_articles (id, title, subtitle, status, featured, views, author_id, reviewer_id, published_at)' => [
                [1, 'Closures', 'in PHP', 'published', true, 100, 1, 2, '2026-01-10 10:00:00'], [2, 'Drafts', null, 'draft', null, 0, 1, null, null],
                [3, 'Joins', 'and rows', 'published', false, 40, 2, 1, '2026-02-10 10:00:00'], [4, 'Old', null, 'archived', false, 7, 3, 2, '2025-06-01 10:00:00'],
                [5, '100% PHP', 'in SQL', 'published', true, 40, 4, null, '2026-03-01 10:00:00'],
            ],
            'port_comments (id, article_id, writer_id, body, rating)' => [
                [1, 1, 2, 'Nice', 5], [2, 1, null, 'Spam', 1], [3, 1, 3, 'Good', null], [4, 3, 1, 'Nice', 4], [5, 3, null, 'Spam', 2], [6, 4, null, 'Old', null],
            ],
            'port_tags (id, name)' => [[1, 'php'], [2, 'sql'], [3, 'unused']],
            'port_article_tags (article_id, tag_id)' => [[1, 1], [3, 1], [3, 2], [5, 2]],
        ];
        foreach ($rows as $table => $values) {
            foreach ($values as $row) {
                $database->execute("INSERT INTO $table VALUES (".implode(', ', array_fill(0, \count($row), '?')).')', $row);
            }
        }
    }

    /**
     * The number of rows that a statement changes, and what the tables hold then.
     *
     * @return array<mixed>
     */
    protected static function written(\Closure $statement): array
    {
        self::$database->pdo->beginTransaction();
        try {
            $count = $statement();
            self::assertGreaterThan(0, $count);

            return [$count, self::$database->fetchAll('SELECT * FROM port_articles ORDER BY id', []), self::$database->fetchAll('SELECT * FROM port_comments ORDER BY id', [])];
        } finally {
            self::$database->pdo->rollBack();
        }
    }

    /**
     * The tables, where the generated keys are counted from the last row of the fixtures.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected static function rowsNow(): array
    {
        $tables = [];
        foreach (['port_articles' => ['id' => 5], 'port_comments' => ['id' => 6, 'article_id' => 5], 'port_article_tags' => ['article_id' => 5]] as $table => $keys) {
            $statement = self::$database->pdo->query("SELECT * FROM $table");
            /** @var list<array<string, mixed>> $rows */
            $rows = false === $statement ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $i => $row) {
                foreach ($keys as $key => $last) {
                    $rows[$i][$key] = $row[$key] > $last ? 'new' : round((float) (is_numeric($row[$key]) ? $row[$key] : 0));
                }
            }
            // the column of the fixtures keeps a time zone for Eyrie only
            $rows = array_map(static fn (array $row) => array_map(static fn (mixed $value) => \is_string($value) && 1 === preg_match('/^(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)/', $value, $m) ? $m[1].' '.$m[2] : $value, $row), $rows);
            usort($rows, static fn (array $a, array $b) => json_encode($a) <=> json_encode($b));
            $tables[$table] = $rows;
        }

        return $tables;
    }

    /** The values that both ORMs give, in the same form. */
    protected static function normalize(mixed $value, mixed $model, bool $isSorted): mixed
    {
        if (\is_array($value) && \is_array($model)) {
            $values = [];
            foreach ($value as $key => $item) {
                $values[$key] = self::normalize($item, $model[$key] ?? $model[0] ?? null, true);
            }
            if (!$isSorted && array_is_list($values)) {
                usort($values, static fn (mixed $a, mixed $b) => json_encode($a) <=> json_encode($b));
            }

            return $values;
        }
        if ($value instanceof Collection) {
            return self::normalize($value->getValues(), $model, false);
        }
        if (\is_object($value) && str_contains($value::class, 'Fixtures\Doctrine') || \is_object($value) && str_contains($value::class, 'Fixtures\Eyrie')) {
            $entity = ['id' => new \ReflectionProperty($value, 'id')->getValue($value)];
            // what Eyrie loaded
            foreach (['author', 'reviewer', 'comments', 'tags', 'articles', 'writer'] as $relation) {
                if (\is_object($model) && property_exists($model, $relation) && new \ReflectionProperty($model, $relation)->isInitialized($model)) {
                    $entity[$relation] = self::normalize(new \ReflectionProperty($value, $relation)->getValue($value), new \ReflectionProperty($model, $relation)->getValue($model), false);
                }
            }

            return $entity;
        }

        return match (true) {
            \is_string($value) && is_numeric($value) => round((float) $value, 6),
            \is_float($value), \is_int($value) => round((float) $value, 6),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => $value,
        };
    }
}
