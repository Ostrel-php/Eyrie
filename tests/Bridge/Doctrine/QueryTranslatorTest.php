<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Eyrie\Bridge\Doctrine\Conversion;
use Eyrie\Bridge\Doctrine\NotConvertible;
use Eyrie\Bridge\Doctrine\Parameter;
use Eyrie\Bridge\Doctrine\ParameterType;
use Eyrie\Bridge\Doctrine\QueryTranslator;
use Eyrie\Database;
use Eyrie\Tests\TestCase;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/** Runs the queries of Doctrine and their conversions on the same tables: they must return the same rows. */
final class QueryTranslatorTest extends TestCase
{
    private const string DOCTRINE = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine\\';
    private const string EYRIE = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie\\';

    private static Database $database;
    private static EntityManager $doctrine;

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
     * @param array<string, array{0: string, 1?: ParameterType, 2?: bool}> $parameters the code of each one, with its type and whether it can be null
     * @param list<string>                                                 $notes
     */
    #[DataProviderExternal(Queries::class, 'converted')]
    public function testTheConvertedQueryReturnsTheSameRows(string $dql, array $parameters, string $expected, string $method = 'getResult', array $notes = [], ?int $offset = null, ?int $limit = null): void
    {
        $conversion = self::translate($dql, $parameters, $method, $offset, $limit);
        $printed = new Standard()->prettyPrintExpr($conversion->code);
        self::assertSame($expected, str_replace(['\\'.self::DOCTRINE, '\\'.__NAMESPACE__.'\Fixtures\\'], '', $printed));
        self::assertSame($notes, $conversion->notes);

        self::$doctrine->clear();
        $values = Queries::values(self::$doctrine);
        $query = self::$doctrine->createQuery($dql)->setFirstResult($offset ?? 0)->setMaxResults($limit);
        foreach ($parameters as $name => [$value]) {
            $value = self::evaluate($value, $values);
            $query->setParameter($name, $value, \is_array($value) ? (\is_int($value[0] ?? null) ? ArrayParameterType::INTEGER : ArrayParameterType::STRING) : null);
        }
        $found = 'execute' === $method ? self::written(static fn () => $query->execute()) : $query->{$method}();

        $file = self::cacheDir().'/converted-'.md5($dql).'.php';
        @mkdir(self::cacheDir());
        file_put_contents($file, "<?php\nreturn static function (\$db, array \$values) {\n    extract(\$values);\n    return ".str_replace(self::DOCTRINE, self::EYRIE, new class extends Standard {
            /** Two closures of a query cannot be on the same line. */
            protected function pExpr_MethodCall(Expr\MethodCall $node): string
            {
                return $this->pDereferenceLhs($node->var)."\n->".$this->pObjectProperty($node->name).'('.$this->pCommaSeparated($node->args).')';
            }
        }->prettyPrintExpr($conversion->code)).";\n};\n");
        $code = require $file;
        self::assertInstanceOf(\Closure::class, $code);
        $run = static fn () => $code(self::$database, Queries::values(null, self::$database));
        $converted = 'execute' === $method ? self::written($run) : $run();
        if ('execute' === $method) {
            self::assertSame($found, $converted);

            return;
        }
        $isSorted = str_contains($dql, 'ORDER BY');
        self::assertNotEmpty($found, 'the query must find rows to prove something');
        self::assertEquals(self::normalize($found, $converted, $isSorted), self::normalize($converted, $converted, $isSorted), $printed);
    }

    /** MySQL, MariaDB and SQLite ignore the case in LIKE, and sort null first. */
    public function testTheOtherDatabasesCompareAndSortInTheirWay(): void
    {
        $conversion = new QueryTranslator(self::$doctrine, isPostgres: false)->translate('SELECT a FROM '.self::DOCTRINE."Article a WHERE a.title LIKE '%PHP' OR LOWER(a.title) LIKE :start ORDER BY a.subtitle", ['start' => new Parameter(self::parse("addcslashes(strtolower(\$start), '%_').'%'"))], self::parse('$db'));
        self::assertSame("\$db->from(Article::class)->where(fn(Article \$a) => str_ends_with(mb_strtolower(\$a->title), 'php') || str_starts_with(mb_strtolower(\$a->title), strtolower(\$start)))->orderBy(fn(Article \$a) => \$a->subtitle)->toList()", str_replace('\\'.self::DOCTRINE, '', new Standard()->prettyPrintExpr($conversion->code)));
        self::assertSame(['null is now sorted after the other values, and no longer before them'], $conversion->notes);
    }

    /** @param array<string, array{0: string, 1?: ParameterType, 2?: bool}> $parameters */
    #[DataProviderExternal(Queries::class, 'refused')]
    public function testWhatHasNoEquivalentIsRefused(string $dql, string $reason, array $parameters = [], string $method = 'getResult'): void
    {
        $this->expectException(NotConvertible::class);
        $this->expectExceptionMessage($reason);
        self::translate($dql, $parameters, $method);
    }

    /**
     * The number of rows that a statement changes, and what the tables hold then.
     *
     * @return array<mixed>
     */
    private static function written(\Closure $statement): array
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

    /** @param array<string, array{0: string, 1?: ParameterType, 2?: bool}> $parameters */
    private static function translate(string $dql, array $parameters, string $method, ?int $offset = null, ?int $limit = null): Conversion
    {
        return new QueryTranslator(self::$doctrine)->translate(
            $dql,
            array_map(static fn (array $p) => new Parameter(self::parse($p[0]), $p[1] ?? ParameterType::Unknown, $p[2] ?? false), $parameters),
            self::parse('$db'),
            $method,
            null === $offset ? null : self::parse((string) $offset),
            null === $limit ? null : self::parse((string) $limit),
        );
    }

    private static function parse(string $code): Expr
    {
        $statement = new ParserFactory()->createForHostVersion()->parse("<?php $code;")[0] ?? null;

        return $statement instanceof Expression ? $statement->expr : throw new \LogicException("$code is not an expression");
    }

    /** @param array<string, mixed> $values */
    private static function evaluate(string $code, array $values): mixed
    {
        extract($values);

        return eval("return $code;");
    }

    /** The values that both ORMs give, in the same form. */
    private static function normalize(mixed $value, mixed $model, bool $isSorted): mixed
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
