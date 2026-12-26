<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Eyrie\Bridge\Doctrine\LazyLoadRecorder;
use Eyrie\Bridge\Doctrine\Port\Analysis;
use Eyrie\Bridge\Doctrine\Port\Project;
use Eyrie\Bridge\Doctrine\Port\Source;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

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
        $project = new Project(array_map(Source::read(...), $files), Analysis::types($files, \dirname(__DIR__, 3)), templates: [self::PROJECT.'/templates']);
        $project->convert();
        $converted = str_replace('Fixtures\Doctrine', 'Fixtures\Eyrie', $project->sources[self::PROJECT.'/doctrine.php']->print());
        if (false !== getenv('UPDATE_PORT')) {
            file_put_contents(self::PROJECT.'/eyrie.php', $converted);
        }
        self::assertStringEqualsFile(self::PROJECT.'/eyrie.php', $converted);
        $templates = $project->templates?->converted() ?? [];
        self::assertSame([], $project->templates?->errors);
        self::assertSame(['_tags.html.twig', 'articles.html.twig'], array_map(basename(...), array_keys($templates)));
        foreach ($templates as $path => $template) {
            if (false !== getenv('UPDATE_PORT')) {
                file_put_contents(self::PROJECT.'/converted/'.basename($path), $template);
            }
            self::assertStringEqualsFile(self::PROJECT.'/converted/'.basename($path), $template);
        }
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
        yield 'discussion' => [static fn ($articles) => $articles->discussion(1)];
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

    /** @param \Closure(Doctrine\Editor|Eyrie\Editor, callable(string, int): object): mixed $write */
    #[DataProvider('writes')]
    public function testTheConvertedCodeWritesTheSame(\Closure $write): void
    {
        self::$doctrine->clear();
        $connection = self::$doctrine->getConnection();
        $before = self::rowsNow();
        $connection->beginTransaction();
        try {
            $editor = new Doctrine\Editor(self::$doctrine, new Doctrine\ArticleRepository(self::$doctrine));
            $write($editor, static fn (string $class, int $id) => self::$doctrine->find('Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine\\'.$class, $id));
            $expected = self::rowsNow();
        } finally {
            $connection->rollBack();
        }
        self::assertNotSame($before, $expected);
        self::$database->pdo->beginTransaction();
        try {
            $class = new \ReflectionClass(Eyrie\Editor::class);
            $given = array_map(static fn (\ReflectionParameter $p) => match ($p->getName()) {
                'em' => self::$doctrine, 'db' => self::$database, default => new Eyrie\ArticleRepository(self::$database),
            }, $class->getConstructor()?->getParameters() ?? []);
            $write($class->newInstanceArgs($given), static fn (string $class, int $id) => self::$database->from('Writer' === $class ? Eyrie\Writer::class : Eyrie\Article::class)->wherePath('id', '=', $id)->first());
            self::assertSame($expected, self::rowsNow());
        } finally {
            self::$database->pdo->rollBack();
        }
    }

    /** @return iterable<string, array{\Closure}> */
    public static function writes(): iterable
    {
        yield 'create' => [static fn ($editor, $find) => $editor->create($find('Writer', 1), 'New')];
        yield 'rename' => [static fn ($editor) => [$editor->rename(1, 'Renamed'), $editor->rename(99, 'None')]];
        yield 'publish' => [static fn ($editor) => $editor->publish(2)];
        yield 'read' => [static fn ($editor, $find) => $editor->read($find('Article', 1))];
        yield 'publishAll' => [static fn ($editor, $find) => $editor->publishAll($find('Writer', 1))];
        yield 'archiveOne' => [static fn ($editor, $find) => $editor->archiveOne($find('Writer', 1))];
        yield 'createWithComments' => [static fn ($editor, $find) => $editor->createWithComments($find('Writer', 1), 'New', 'One', 'Two')];
        yield 'comment' => [static fn ($editor) => $editor->comment(1, 2, 'Again')];
        yield 'moderate' => [static fn ($editor) => $editor->moderate(1)];
        yield 'retag' => [static fn ($editor) => $editor->retag(3, ['sql', 'unused'])];
        yield 'delete' => [static fn ($editor) => $editor->delete(6)];
        yield 'deleteArticle' => [static fn ($editor) => $editor->deleteArticle(4)];
        yield 'deleteSpam' => [static fn ($editor) => $editor->deleteSpam()];
        yield 'answer' => [static fn ($editor) => $editor->answer(1, 'Thanks')];
        yield 'import' => [static fn ($editor, $find) => $editor->import($find('Writer', 1), ['A', 'B', 'C'])];
        yield 'write, a new one' => [static fn ($editor, $find) => $editor->write(null, $find('Writer', 1), 'New')];
        yield 'write, a known one' => [static fn ($editor, $find) => $editor->write(1, $find('Writer', 1), 'Changed')];
        yield 'save' => [static fn ($editor, $find) => $editor->save($find('Writer', 1), 'New')];
        yield 'move' => [static fn ($editor) => $editor->move(1, 3)];
    }

    public function testTheRelationsAreLoaded(): void
    {
        self::$doctrine->clear();
        $found = new Doctrine\Editor(self::$doctrine, new Doctrine\ArticleRepository(self::$doctrine))->summary(1);
        self::assertContains('spam', $found);
        $editor = new \ReflectionClass(Eyrie\Editor::class);
        $converted = $editor->newInstanceArgs(array_map(static fn (\ReflectionParameter $p) => match ($p->getName()) {
            'em' => self::$doctrine, 'db' => self::$database, default => new Eyrie\ArticleRepository(self::$database),
        }, $editor->getConstructor()?->getParameters() ?? []));
        self::assertSame($found, $converted->summary(1));
    }

    public function testTheTemplatesReceiveTheirRelations(): void
    {
        self::$doctrine->clear();
        $twig = static fn (string ...$directories) => new Environment(new FilesystemLoader(array_map(static fn (string $directory) => self::PROJECT.'/'.$directory, $directories)), ['strict_variables' => true]);
        $doctrine = new Doctrine\Pages(self::$doctrine, $twig('templates'));
        $eyrie = new Eyrie\Pages(self::$database, $twig('converted', 'templates'));
        $page = $doctrine->articles();
        self::assertStringContainsString('3 comments, by Bob, Cid', $page);
        self::assertSame(self::text($page), self::text($eyrie->articles()));

        $writers = [self::$doctrine->find(Doctrine\Writer::class, 1), self::$database->from(Eyrie\Writer::class)->where(static fn (Eyrie\Writer $w) => 1 === $w->id)->include(static fn (Eyrie\Writer $w) => $w->articles)->first()];
        self::assertNotNull($writers[0]);
        self::assertNotNull($writers[1]);
        foreach ([1 => [true, true, true], 3 => [false, false, false]] as $id => $expected) {
            self::assertSame($expected, $doctrine->compare($id, $writers[0]));
            self::assertSame($expected, $eyrie->compare($id, $writers[1]));
        }
    }

    /** What the code hides from the analysis is seen while it runs. */
    public function testTheLazyLoadsAreRecorded(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'eyrie-lazy-loads');
        try {
            $configuration = self::$doctrine->getConfiguration();
            $configuration->setMiddlewares([new LazyLoadRecorder($file)]);
            $manager = new EntityManager(DriverManager::getConnection(['driverClass' => PdoDriver::class, 'driverOptions' => [self::$database->pdo]], $configuration), $configuration);
            $configuration->setMiddlewares([]);
            $twig = new Environment(new FilesystemLoader(self::PROJECT.'/templates'));
            new Doctrine\Pages($manager, $twig)->hidden(1, 'comments', 'writer');
            new Doctrine\Pages($manager, $twig)->articles();
            $manager->clear();
            $writer = $manager->find(Doctrine\Writer::class, 1);
            self::assertNotNull($writer);
            self::assertCount(2, $writer->articles);

            $records = array_map(static fn (string $line) => json_decode($line, true), file($file, \FILE_IGNORE_NEW_LINES) ?: []);
            self::assertContains(['Article', ['comments']], self::paths($records));
            self::assertContains(['Article', ['comments', 'writer']], self::paths($records));
            self::assertContains('articles.html.twig', array_column(array_column($records, 'read'), 0));

            $files = [__DIR__.'/Fixtures/doctrine.php', self::PROJECT.'/doctrine.php'];
            $project = new Project(array_map(Source::read(...), $files), Analysis::types($files, \dirname(__DIR__, 3)), templates: [self::PROJECT.'/templates'], recorded: $file);
            $project->convert();
            $code = $project->sources[self::PROJECT.'/doctrine.php']->print();
            self::assertMatchesRegularExpression('/function hidden.*?->include\(\s+fn\(Article \$a\) => \$a->comments,\s+fn\(Comment \$c\) => \$c->writer,.*?\n    }/s', $code);
            self::assertSame(['"articles" of Writer, read by '.__FILE__.':'.(new \ReflectionMethod($this, __FUNCTION__)->getStartLine() + 14)], $project->includes->unattached);
        } finally {
            unlink($file);
        }
    }

    /**
     * @param array<mixed> $records
     *
     * @return list<array{string, mixed}>
     */
    private static function paths(array $records): array
    {
        $paths = [];
        foreach ($records as $record) {
            self::assertIsArray($record);
            self::assertIsString($record['class']);
            $paths[] = [substr((string) strrchr($record['class'], '\\'), 1), $record['path']];
        }

        return $paths;
    }

    private static function text(string $page): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $page));
    }

    /**
     * The tables, where the generated keys are counted from the last row of the fixtures.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function rowsNow(): array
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
}
