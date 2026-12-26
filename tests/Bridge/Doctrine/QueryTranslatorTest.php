<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Eyrie\Bridge\Doctrine\Conversion;
use Eyrie\Bridge\Doctrine\NotConvertible;
use Eyrie\Bridge\Doctrine\Parameter;
use Eyrie\Bridge\Doctrine\ParameterType;
use Eyrie\Bridge\Doctrine\QueryTranslator;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/** Runs the queries of Doctrine and their conversions on the same tables: they must return the same rows. */
final class QueryTranslatorTest extends DoctrineTestCase
{
    private const string DOCTRINE = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine\\';
    private const string EYRIE = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie\\';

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
}
