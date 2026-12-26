<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Eyrie\Bridge\Doctrine\Port\Analysis;
use Eyrie\Bridge\Doctrine\Port\Project;
use Eyrie\Bridge\Doctrine\Port\Source;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use PHPUnit\Framework\Attributes\DataProvider;

/** Converts an application, then runs both on the same tables. */
final class PortTest extends DoctrineTestCase
{
    private const string PROJECT = __DIR__.'/Fixtures/project';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once self::PROJECT.'/doctrine.php';
        require_once self::PROJECT.'/eyrie.php';
    }

    /** Run with UPDATE_PORT=1 to write what the port gives. */
    public function testTheApplicationIsConverted(): void
    {
        $files = [__DIR__.'/Fixtures/doctrine.php', self::PROJECT.'/doctrine.php'];
        $project = new Project(array_map(Source::read(...), $files), Analysis::types($files, \dirname(__DIR__, 3)));
        $project->convert();
        $converted = str_replace('Fixtures\Doctrine', 'Fixtures\Eyrie', $project->sources[self::PROJECT.'/doctrine.php']->print());
        if (false !== getenv('UPDATE_PORT')) {
            file_put_contents(self::PROJECT.'/eyrie.php', $converted);
        }
        self::assertStringEqualsFile(self::PROJECT.'/eyrie.php', $converted);
    }

    /** @param \Closure(Doctrine\ArticleRepository|Eyrie\ArticleRepository, Doctrine\Blog|Eyrie\Blog, callable(int): object): mixed $call */
    #[DataProvider('calls')]
    public function testTheConvertedCodeDoesTheSame(\Closure $call): void
    {
        self::$doctrine->clear();
        $articles = new Doctrine\ArticleRepository(self::$doctrine);
        $found = $call($articles, new Doctrine\Blog(self::$doctrine, $articles), static fn (int $id) => self::$doctrine->find(Doctrine\Writer::class, $id));
        $articles = new Eyrie\ArticleRepository(self::$database);
        $class = new \ReflectionClass(Eyrie\Blog::class);
        $given = array_map(static fn (\ReflectionParameter $p) => match ($p->getName()) {
            'em' => self::$doctrine, 'db' => self::$database, default => $articles,
        }, $class->getConstructor()?->getParameters() ?? []);
        $converted = $call($articles, $class->newInstanceArgs($given), static fn (int $id) => self::$database->from(Eyrie\Writer::class)->where(static fn (Eyrie\Writer $w) => $w->id === $id)->first());
        self::assertNotEmpty($found);
        self::assertEquals(self::normalize($found, $converted, true), self::normalize($converted, $converted, true));
    }

    /** @return iterable<string, array{\Closure}> */
    public static function calls(): iterable
    {
        yield 'published' => [static fn ($articles) => $articles->published()];
        yield 'search, no filter' => [static fn ($articles) => $articles->search(null, null, [], 'title', 'ASC')];
        yield 'search, all the filters' => [static fn ($articles, $blog, $writer) => $articles->search('s', $writer(2), ['php'], 'views', 'desc')];
        yield 'search, tags' => [static fn ($articles) => $articles->search(null, null, ['php', 'sql'], 'views', 'DESC')];
        yield 'countVisible' => [static fn ($articles) => $articles->countVisible(50)];
        yield 'lines' => [static fn ($articles) => $articles->lines()];
        yield 'withWords' => [static fn ($articles) => $articles->withWords(['Clo', 'PHP'])];
        yield 'withWords, none' => [static fn ($articles) => $articles->withWords([])];
        yield 'page' => [static fn ($articles) => [\count($articles->page(2, 2)), iterator_to_array($articles->page(2, 2))]];
        yield 'counted' => [static fn ($articles) => [$articles->counted(true), $articles->counted(false)]];
        yield 'changed' => [static fn ($articles) => $articles->changed(40)];
        yield 'byStatus' => [static fn ($articles) => $articles->byStatus(Status::Published, Status::Draft)];
        yield 'finders' => [static fn ($articles, $blog, $writer) => [$articles->find(2), $articles->find('3'), $articles->find(99), $articles->count(['author' => $writer(1)]), $articles->findOneBy(['subtitle' => null], ['id' => 'DESC']), \count($articles->findAll())]];
        yield 'article' => [static fn ($articles, $blog) => $blog->article(3)];
        yield 'titled' => [static fn ($articles, $blog) => $blog->titled('Joins')];
        yield 'tags' => [static fn ($articles, $blog) => [$blog->tags(), $blog->tag('sql')]];
        yield 'reviewedBy' => [static fn ($articles, $blog, $writer) => [$blog->reviewedBy(null), $blog->reviewedBy($writer(2))]];
        yield 'numberOf' => [static fn ($articles, $blog, $writer) => $blog->numberOf($writer(1))];
        yield 'popular' => [static fn ($articles, $blog) => $blog->popular(40)];
        yield 'authors' => [static fn ($articles, $blog) => $blog->authors()];
        yield 'titles' => [static fn ($articles, $blog) => $blog->titles()];
    }

    public function testTheConvertedStatementsWriteTheSame(): void
    {
        $articles = new Doctrine\ArticleRepository(self::$doctrine);
        $found = self::written(static fn () => new Doctrine\Blog(self::$doctrine, $articles)->archive(50));
        $blog = new Eyrie\Blog(self::$doctrine, new Eyrie\ArticleRepository(self::$database), self::$database);
        self::assertSame($found, self::written(static fn () => $blog->archive(50)));
    }
}
