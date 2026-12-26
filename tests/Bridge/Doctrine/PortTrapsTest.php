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

/** Converts the code that is easy to convert wrongly: it does the same, or a comment tells what to check. */
final class PortTrapsTest extends DoctrineTestCase
{
    private const string PROJECT = __DIR__.'/Fixtures/traps';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        interface_exists(\Symfony\Component\Form\FormInterface::class) || require_once self::PROJECT.'/form.php';
        require_once self::PROJECT.'/doctrine.php';
        require_once self::PROJECT.'/eyrie.php';
    }

    /** Run with UPDATE_PORT=1 to write what the port gives. */
    public function testTheTrapsAreConverted(): void
    {
        $files = [__DIR__.'/Fixtures/doctrine.php', self::PROJECT.'/doctrine.php'];
        $project = new Project(array_map(Source::read(...), $files), Analysis::types([...$files, self::PROJECT.'/form.php'], \dirname(__DIR__, 3)), templates: [self::PROJECT.'/templates']);
        $project->convert();
        $converted = [
            self::PROJECT.'/eyrie.php' => str_replace('Fixtures\Doctrine', 'Fixtures\Eyrie', $project->sources[self::PROJECT.'/doctrine.php']->print()),
        ];
        foreach (['long', 'short', 'show'] as $template) {
            $converted[self::PROJECT."/converted/$template.html.twig"] = $project->templates?->converted()[self::PROJECT."/templates/$template.html.twig"] ?? '';
        }
        self::assertSame([self::PROJECT.'/templates/broken.html.twig'], array_keys($project->templates->errors ?? []));
        foreach ($converted as $file => $code) {
            if (false !== getenv('UPDATE_PORT')) {
                file_put_contents($file, $code);
            }
            self::assertStringEqualsFile($file, $code);
        }
    }

    /** @param \Closure(Doctrine\Reader|Eyrie\Reader, callable(int): object): mixed $read */
    #[DataProvider('reads')]
    public function testTheConvertedCodeReadsTheSame(\Closure $read): void
    {
        self::$doctrine->clear();
        $reader = new Doctrine\Reader(self::$doctrine, new Doctrine\TagRepository(self::$doctrine), new Doctrine\CommentRepository(self::$doctrine));
        $connection = self::$doctrine->getConnection();
        $connection->beginTransaction(); // for the lock
        try {
            $expected = $read($reader, static fn (int $id) => self::$doctrine->find(Doctrine\Writer::class, $id));
        } finally {
            $connection->rollBack();
        }
        self::$database->pdo->beginTransaction();
        try {
            $converted = $read(self::converted(Eyrie\Reader::class), static fn (int $id) => self::$database->from(Eyrie\Writer::class)->where(static fn (Eyrie\Writer $w) => $w->id === $id)->first());
        } finally {
            self::$database->pdo->rollBack();
        }
        self::assertEquals(self::normalize($expected, $converted, true), self::normalize($converted, $converted, true));
    }

    /** @return iterable<string, array{\Closure}> */
    public static function reads(): iterable
    {
        yield 'spam, with named arguments' => [static fn ($reader) => $reader->spam()];
        yield 'lockedComment' => [static fn ($reader) => $reader->lockedComment(2)];
        yield 'subtitle' => [static fn ($reader) => $reader->subtitle(1)];
        yield 'subtitle, a value that is null' => [static fn ($reader) => [$reader->subtitle(2)]];
        yield 'ratings, without the keys of the filter' => [static fn ($reader) => array_keys($reader->ratings(1))];
        yield 'byStatus, with a variable that changes' => [static function ($reader) {
            $labels = [];

            return [$reader->byStatus(Status::Draft, [Status::Published], $labels), $labels];
        }];
        yield 'of, an entity' => [static fn ($reader, $writer) => $reader->of($writer(1))];
        yield 'others, with a new entity' => [static fn ($reader) => $reader->others(1)];
    }

    /** @param \Closure(Doctrine\Listing|Eyrie\Listing|Doctrine\Collected|Eyrie\Collected): mixed $read */
    #[DataProvider('lists')]
    public function testTheConvertedListsAreTheSame(\Closure $read, string $class = 'Listing'): void
    {
        self::$doctrine->clear();
        $names = ['Listing' => [Doctrine\Listing::class, Eyrie\Listing::class], 'Collected' => [Doctrine\Collected::class, Eyrie\Collected::class]];
        $expected = $read(new $names[$class][0](self::$doctrine));
        $converted = $read(self::converted($names[$class][1]));
        self::assertEquals(self::normalize($expected, $converted, true), self::normalize($converted, $converted, true));
    }

    /** @return iterable<string, array{0: \Closure, 1?: string}> */
    public static function lists(): iterable
    {
        yield 'sorted by a title' => [static fn ($list) => $list->sorted('title')];
        yield 'sorted by the views' => [static fn ($list) => $list->sorted('views')];
        yield 'sorted by nothing' => [static fn ($list) => $list->sorted('')];
        yield 'filtered by a title' => [static fn ($list) => $list->filtered('SQL', null)];
        yield 'filtered by the views' => [static fn ($list) => $list->filtered(null, 10)];
        yield 'filtered by nothing' => [static fn ($list) => $list->filtered(null, null)];
        yield 'hydrated' => [static fn ($list) => $list->hydrated(1)];
        yield 'hydrated, without a row' => [static fn ($list) => $list->hydrated(99)];
        yield 'byAuthor' => [static fn ($list) => $list->byAuthor(...$list->writers(1, 2))];
        yield 'byAuthor, without an author' => [static fn ($list) => $list->byAuthor()];
        yield 'newest' => [static fn ($list) => [$list->newest(false), $list->newest(true)]];
        yield 'twice' => [static fn ($list) => $list->twice(0)];
        yield 'export' => [static fn ($list) => iterator_to_array($list->export(), false)];
        yield 'numbers' => [static fn ($collected) => $collected->numbers(1), 'Collected'];
        yield 'names' => [static fn ($collected) => $collected->names(1, 2), 'Collected'];
        yield 'pair' => [static fn ($collected) => $collected->pair(1, 2), 'Collected'];
    }

    public function testAMissingRowIsStillAnError(): void
    {
        $this->expectException(\Doctrine\ORM\NoResultException::class);
        self::converted(Eyrie\Reader::class)->subtitle(99);
    }

    /** @param \Closure(Doctrine\Steps|Eyrie\Steps, callable(int): object, object): mixed $write */
    #[DataProvider('writes')]
    public function testTheConvertedCodeWritesTheSame(\Closure $write): void
    {
        self::$doctrine->clear();
        $connection = self::$doctrine->getConnection();
        $before = self::rowsNow();
        $connection->beginTransaction();
        try {
            $new = new Doctrine\Article();
            $new->author = self::$doctrine->find(Doctrine\Writer::class, 1) ?? self::fail('No writer');
            $write(new Doctrine\Steps(self::$doctrine), static fn (int $id) => self::$doctrine->find(Doctrine\Article::class, $id), $new);
            $expected = self::rowsNow();
        } finally {
            $connection->rollBack();
        }
        self::assertNotSame($before, $expected);
        self::$database->pdo->beginTransaction();
        try {
            $new = new Eyrie\Article();
            $new->author = self::$database->from(Eyrie\Writer::class)->where(static fn (Eyrie\Writer $w) => 1 === $w->id)->first() ?? self::fail('No writer');
            $write(self::converted(Eyrie\Steps::class), static fn (int $id) => self::$database->from(Eyrie\Article::class)->include(static fn (Eyrie\Article $a) => $a->comments)->where(static fn (Eyrie\Article $a) => $a->id === $id)->first(), $new);
            self::assertSame($expected, self::rowsNow());
        } finally {
            self::$database->pdo->rollBack();
        }
    }

    /** @return iterable<string, array{\Closure}> */
    public static function writes(): iterable
    {
        $filled = static function (Doctrine\Article|Eyrie\Article $article): object {
            [$article->title, $article->status, $article->views] = ['New', Status::Draft, 0];

            return $article;
        };
        yield 'batch' => [static fn ($steps) => $steps->batch([1, 3])];
        yield 'rate, with a comment removed by another branch' => [static fn ($steps) => $steps->rate(1, [1 => 0, 2 => 3, 3 => 4])];
        yield 'number, changed after a first flush()' => [static fn ($steps, $find) => $steps->number($find(1))];
        yield 'number, a new one' => [static fn ($steps, $find, $new) => $steps->number($filled($new))];
        yield 'check' => [static fn ($steps) => $steps->check(1)];
        yield 'commented' => [static fn ($steps, $find) => $steps->commented($find(1), 'Again')];
        yield 'commented, a new one' => [static fn ($steps, $find, $new) => $steps->commented($filled($new), 'First')];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function converted(string $class): object
    {
        $reflection = new \ReflectionClass($class);

        return $reflection->newInstanceArgs(array_map(static fn (\ReflectionParameter $p) => match ($p->getName()) {
            'em' => self::$doctrine,
            'tags' => new \ReflectionClass(Eyrie\TagRepository::class)->newInstanceWithoutConstructor(), // still one of Doctrine
            'comments' => new Eyrie\CommentRepository(self::$database),
            default => self::$database,
        }, $reflection->getConstructor()?->getParameters() ?? []));
    }
}
