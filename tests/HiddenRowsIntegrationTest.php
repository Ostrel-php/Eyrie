<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Bridge\Ostrel\QueryPaginator;
use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Filter;
use Eyrie\Query;
use Eyrie\QueryLogger;
use Eyrie\Tests\Fixtures\Filters\Only;
use Eyrie\Tests\Fixtures\Hidden\Post;
use Eyrie\Tests\Fixtures\Hidden\Remark;
use Eyrie\Tests\Fixtures\Hidden\Section;
use Eyrie\Tests\Fixtures\Hidden\Writer;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a query, a write or a count must not do with the rows that a filter hides (ADR 0030). Each test runs in a transaction rolled back afterwards. */
final class HiddenRowsIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database(seeded: false);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/Fixtures/Hidden');
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
        unset($this->database); // closes the connection: PHPUnit keeps the test
    }

    /** The posts of "old" are hidden, and so is this section: a hidden section read as null would show them again. */
    public function testTheConditionOfAFilterDoesNotReadTheRowsThatTheQueryHides(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::notInOld(), self::sections());
        $titles = static fn (Query $query) => array_column($query->toList(), 'title');
        $all = $filtered->from(Post::class)->orderBy(static fn (Post $p) => $p->id);

        self::assertSame(['live', 'none'], $titles($all));
        self::assertSame(['live', 'none'], $titles($all->include(static fn (Post $p) => $p->section)));
        self::assertSame(['live', 'none'], $titles($all->where(static fn (Post $p) => 'zz' !== $p->section?->name)));
        self::assertSame(['live', 'none'], $titles($filtered->from(Post::class)->orderBy(static fn (Post $p) => $p->section?->name)));
        self::assertSame([null, 'live'], $filtered->from(Post::class)->orderByDescending(static fn (Post $p) => $p->id)->select(static fn (Post $p) => $p->section?->name)->toList());
        self::assertSame(2, $filtered->from(Post::class)->where(static fn (Post $p) => 'zz' !== $p->section?->name)->update(static fn (Post $p) => ['views' => 1]));

        $writers = $filtered->from(Writer::class)->include(static fn (Writer $w) => $w->posts, static fn (Post $p) => $p->section)->orderBy(static fn (Writer $w) => $w->id)->toList();
        self::assertSame([['live'], ['none']], array_map(static fn (Writer $w) => array_column($w->posts, 'title'), $writers));
    }

    /** MySQL 8.4 turned the EXISTS of the filter into a semijoin that forgot its conditions, from some hundreds of rows. */
    public function testAFilterThatReadsARelationHoldsOnManyRows(): void
    {
        $writer = new Writer('ann');
        $this->database->insert($writer);
        $sections = [];
        foreach (range(0, 199) as $i) {
            $sections[] = new Section("s$i", 0 === $i % 7, 0 === $i ? null : $sections[intdiv($i, 3)] ?? null);
            $this->database->insert($sections[$i]);
        }
        $this->database->insert(...array_map(static fn (int $i) => new Post("p$i", $writer, 0 === $i % 5 ? null : $sections[$i % 200]), range(0, 599)));
        $hidden = array_column(array_filter($sections, static fn (Section $s) => $s->archived || true === $s->parent?->archived), 'name');
        $filtered = $this->database->filtered(new Only(Section::class, static fn (Section $s) => !$s->archived && true !== $s->parent?->archived));
        // the same rows, by the list of a query
        $shown = $this->database->from(Section::class)->where(static fn (Section $s) => !$s->archived && true !== $s->parent?->archived)->select(static fn (Section $s) => $s->id);
        $listed = $this->database->filtered(new Only(Section::class, static fn (Section $s) => \in_array($s->id, $shown->toList(), true)));
        foreach (range(1, 2) as $ignored) {
            $names = $listed->from(Post::class)->select(static fn (Post $p) => $p->section?->name)->toList();
            self::assertCount(600, $names);
            self::assertSame([], array_values(array_intersect($names, $hidden)), 'filtered by the list of a query');
        }

        foreach (['first run', 'second run, with the statistics of the first one'] as $run) {
            $names = $filtered->from(Post::class)->select(static fn (Post $p) => $p->section?->name)->toList();
            self::assertCount(600, $names, $run);
            self::assertSame([], array_values(array_intersect($names, $hidden)), $run);
            $included = $filtered->from(Post::class)->include(static fn (Post $p) => $p->section)->toList();
            self::assertSame([], array_values(array_intersect(array_map(static fn (Post $p) => $p->section?->name, $included), $hidden)), $run);
        }
    }

    public function testAHiddenRelationIsNotErasedByAnUpdate(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::sections());
        $post = $filtered->from(Post::class)->where(static fn (Post $p) => 'old' === $p->title)->include(static fn (Post $p) => $p->section)->first() ?? self::fail();
        self::assertNull($post->section);

        $post->views = 7;
        $filtered->update($post);
        self::assertSame(['old', 7], $this->section('old'));

        $writer = $filtered->from(Writer::class)->where(static fn (Writer $w) => 'ann' === $w->name)->include(static fn (Writer $w) => $w->posts, static fn (Post $p) => $p->section)->first() ?? self::fail();
        $this->database->update(...$writer->posts);
        self::assertSame(['old', 7], $this->section('old'), 'from a collection');

        // a relation that the application gives, then removes, is written
        $post->section = $this->database->from(Section::class)->where(static fn (Section $s) => 'live' === $s->name)->first();
        $this->database->update($post);
        self::assertSame(['live', 7], $this->section('old'));
        $post->section = null;
        $this->database->update($post);
        self::assertSame([null, 7], $this->section('old'));
    }

    /** The limit that the guide documents, and its remedy. */
    public function testACopyOfAnEntityWithAHiddenRelationNeedsATracker(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::sections());
        $read = static fn (): Post => $filtered->from(Post::class)->where(static fn (Post $p) => 'old' === $p->title)->include(static fn (Post $p) => $p->section)->first() ?? self::fail();
        $unserialized = unserialize(serialize($read()));
        self::assertInstanceOf(Post::class, $unserialized);

        foreach ([clone $read(), $unserialized] as $i => $copy) {
            $tracker = $filtered->track($copy);
            $copy->views = $i + 1;
            self::assertSame(1, $tracker->save());
            self::assertSame(['old', $i + 1], $this->section('old'));
        }

        $filtered->update(clone $read());
        self::assertSame([null, 2], $this->section('old'), 'without a tracker, the null is written');
    }

    public function testARelationGivenByAFailedWriteIsStillHidden(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::sections());
        $post = $filtered->from(Post::class)->where(static fn (Post $p) => 'old' === $p->title)->include(static fn (Post $p) => $p->section)->first() ?? self::fail();
        $post->section = new Section('not inserted');
        $failure = null;
        try {
            $this->database->update($post);
        } catch (\Throwable $failure) {
        }
        self::assertInstanceOf(LogicException::class, $failure, 'its section has no primary key');
        $post->section = null;
        $this->database->update($post);

        self::assertSame(['old', 0], $this->section('old'));
    }

    public function testACountWithoutFilterDoesNotSort(): void
    {
        $this->posts();
        $statements = [];
        $database = new Database($this->database->pdo, static::cacheDir(), logger: new class($statements) implements QueryLogger {
            /** @param list<string> $statements */
            public function __construct(private array &$statements)
            {
            }

            public function log(string $sql, array $params, float $milliseconds): void
            {
                $this->statements[] = $sql;
            }
        });
        $sorted = $database->from(Post::class)->orderBy(static fn (Post $p) => $p->writer->name);

        self::assertSame(3, $sorted->count());
        self::assertSame(2, $sorted->take(2)->count());
        self::assertStringNotContainsString('ORDER BY', $statements[0] ?? 'ORDER BY');
        self::assertStringContainsString('ORDER BY', $statements[1] ?? '');
    }

    public function testAPaginatedListIsCountedWithItsSort(): void
    {
        $this->posts();
        $page = new QueryPaginator()->paginate($this->database->filtered(self::writers())->from(Post::class), new Pagination(1, 10), Sort::fromString('writer', ['writer']), sortFields: ['writer' => 'writer.name']);

        self::assertCount(2, $page->items);
        self::assertSame(2, $page->totalItems);
    }

    public function testACountAgreesWithTheListThatLeavesRowsOut(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::writers());
        $posts = $filtered->from(Post::class);
        self::assertSame(3, $posts->count(), 'the writer is not read');

        foreach ([$posts->include(static fn (Post $p) => $p->writer), $posts->select(static fn (Post $p) => $p->writer->name)] as $query) {
            self::assertCount(2, $query->toList());
            self::assertSame(2, $query->count());
            $hidden = $query->where(static fn (Post $p) => 'none' === $p->title);
            self::assertNull($hidden->first());
            self::assertFalse($hidden->any());
            self::assertSame(0, $hidden->delete());
        }
        self::assertSame(3, $this->database->from(Post::class)->include(static fn (Post $p) => $p->writer)->count());
    }

    public function testARelationMissingBeforeOneThatCannotBeNullKeepsTheRow(): void
    {
        $this->posts();
        $this->database->insert($live = new Remark('on live', $this->post('live')), $old = new Remark('on old', $this->post('old')));
        $this->database->insert(new Remark('to live', $this->post('live'), answers: $live), new Remark('to old', $this->post('live'), answers: $old));
        $db = $this->database->filtered(new Only(Post::class, static fn (Post $p) => 'old' !== $p->title));

        $answers = $db->from(Remark::class)->orderBy(static fn (Remark $r) => $r->id)->select(static fn (Remark $r) => [$r->body, $r->answers?->post->title])->toList();
        self::assertSame([['on live', null], ['on old', null], ['to live', 'live']], $answers, 'a remark that answers nothing is kept, one that answers a remark on a hidden post is not');
    }

    /** Both subqueries have the alias s1 and join a writer: it can be null in the second one only. */
    public function testTwoSubqueriesDoNotShareTheirJoins(): void
    {
        $this->posts();
        $this->database->insert(new Remark('hidden writer', $this->post('live'), $this->writer('bob')));
        $db = $this->database->filtered(self::writers());

        $titles = $db->from(Post::class)
            ->where(static fn (Post $p) => $db->from(Post::class)->any(static fn (Post $o) => $o->id === $p->id && 'zz' !== $o->writer->name) && array_any($p->remarks, static fn (Remark $r) => 'ann' !== $r->writer?->name))
            ->select(static fn (Post $p) => $p->title)->toList();

        self::assertSame(['live'], $titles, 'the remark of a hidden writer has none');
    }

    public function testALongPathDoesNotLoseTheFilter(): void
    {
        $this->posts();
        $this->database->insert($top = new Section('top'));
        $this->database->insert(new Post('secret', $this->writer('ann'), $top));
        $this->database->insert($middle = new Section('middle', administrativeSupervisingSection: $top));
        $this->database->insert($low = new Section('low', administrativeSupervisingSection: $middle));
        $this->database->insert(new Post('low', $this->writer('ann'), $low));
        $read = static fn (Database $db) => $db->from(Post::class)->where(static fn (Post $p) => 'low' === $p->title)->select(static fn (Post $p) => $p->section?->administrativeSupervisingSection?->administrativeSupervisingSection?->name)->toList();
        self::assertSame(['top'], $read($this->database));

        self::assertSame([null], $read($this->database->filtered(new Only(Section::class, static fn (Section $s) => !array_any($s->posts, static fn (Post $p) => 'secret' === $p->title)))));
        self::assertSame([null], $read($this->database->filtered(new Only(Section::class, static fn (Section $s) => 'top' !== $s->name && 'zz' !== $s->parent?->name))));
    }

    public function testFiltersThatReadEachOtherEnd(): void
    {
        $this->posts();
        $filtered = $this->database->filtered(
            new Only(Post::class, static fn (Post $p) => !$p->writer->blocked),
            new Only(Writer::class, static fn (Writer $w) => array_any($w->posts, static fn (Post $p) => 'none' !== $p->title)),
        );

        self::assertSame(['ann'], $filtered->from(Writer::class)->select(static fn (Writer $w) => $w->name)->toList());
        self::assertSame(['live', 'old'], $filtered->from(Post::class)->where(static fn (Post $p) => 'zz' !== $p->writer->name)->orderBy(static fn (Post $p) => $p->title)->select(static fn (Post $p) => $p->title)->toList());
        self::assertSame(1, $filtered->from(Writer::class)->where(static fn (Writer $w) => array_any($w->posts, static fn (Post $p) => $p->views < 10))->count(), 'the condition of Post is not filtered by the one of Writer');
    }

    public function testTheSubqueriesOfAFilterAreNotFiltered(): void
    {
        $this->posts();
        $this->database->insert(new Remark('spam', $this->post('live')));
        $filtered = $this->database->filtered(
            new Only(Post::class, static fn (Post $p) => !array_any($p->remarks, static fn (Remark $r) => 'spam' === $r->body)),
            new Only(Remark::class, static fn (Remark $r) => 'spam' !== $r->body),
        );

        self::assertSame(['none', 'old'], $filtered->from(Post::class)->orderBy(static fn (Post $p) => $p->title)->select(static fn (Post $p) => $p->title)->toList());
    }

    /** With some plans, MySQL gave a row for each time that its value is in the list. */
    public function testAListWithTheSameValueTwice(): void
    {
        $this->posts();
        $titles = $this->database->from(Post::class)->where(static fn (Post $p) => \in_array($p->title, ['live', 'old', 'live', 'live'], true))->orderBy(static fn (Post $p) => $p->id)->toSql();
        self::assertSame(['live', 'old'], $this->database->from(Post::class)->where(static fn (Post $p) => \in_array($p->title, ['live', 'old', 'live', 'live'], true))->orderBy(static fn (Post $p) => $p->id)->select(static fn (Post $p) => $p->title)->toList());
        if (self::isMysql()) {
            self::assertSame(['["live","old"]'], $titles[1]);
        }
    }

    public function testAnInnerQueryIsOnlyAskedForItsOwnEntities(): void
    {
        $this->posts();
        $inner = $this->database->filtered(self::writers());

        self::assertSame(1, $this->database->from(Post::class)->where(static fn (Post $p) => 'zz' !== $p->writer->name && $inner->from(Section::class)->any(static fn (Section $s) => $s->name === $p->title && !$s->archived))->count());
    }

    public function testAnIncludedCollectionFilteredThroughARelationLeavesRowsOut(): void
    {
        $this->posts();
        $this->database->insert(new Post('second', $this->writer('ann'), $this->post('none')->section));
        $this->database->insert(new Remark('one', $this->post('live')), new Remark('two', $this->post('none')));
        $live = $this->database->filtered(self::writers())->from(Section::class)->where(static fn (Section $s) => 'live' === $s->name)
            ->include(static fn (Section $s) => array_filter($s->posts, static fn (Post $p) => 'zz' !== $p->writer->name))->first() ?? self::fail();
        self::assertSame(['live'], array_column($live->posts, 'title'));

        $this->database->from(Post::class)->where(static fn (Post $p) => 'live' === $p->title)->update(fn (Post $p) => ['writer' => $this->writer('bob')]);
        $live = $this->database->filtered(self::writers())->from(Section::class)->where(static fn (Section $s) => 'live' === $s->name)
            ->include(static fn (Section $s) => array_filter($s->posts, static fn (Post $p) => 'zz' !== $p->writer->name))->first() ?? self::fail();
        self::assertSame([], $live->posts);
    }

    /** @return iterable<string, array{\Closure(Database, Database): mixed}> */
    public static function inner(): iterable
    {
        yield 'filters' => [static fn (Database $outer, Database $inner) => $outer->from(Post::class)->where(static fn (Post $p) => $inner->from(Writer::class)->any(static fn (Writer $w) => $w->id === $p->writer->id))->count()];
        yield 'filters of a join' => [static fn (Database $outer, Database $inner) => $outer->from(Section::class)->where(static fn (Section $s) => $inner->from(Post::class)->any(static fn (Post $p) => $p->writer->name === $s->name))->count()];
    }

    /** @param \Closure(Database, Database): mixed $query */
    #[DataProvider('inner')]
    public function testAnInnerQueryWithOtherFiltersIsRefused(\Closure $query): void
    {
        $this->posts();
        $filtered = $this->database->filtered(self::writers());
        self::assertIsInt($query($filtered, $filtered));
        self::assertIsInt($query($filtered, $this->database), 'the filters of the query around apply');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('which has not the filters of the inner one for '.Writer::class);
        $query($this->database, $filtered);
    }

    public function testACursorDoesNotDependOnTheValuesOfAFilter(): void
    {
        $this->posts();
        $page = fn (int $now, ?string $cursor) => $this->database->filtered(new Only(Post::class, static fn (Post $p) => $p->views < $now))
            ->from(Writer::class)->orderByDescending(static fn (Writer $w) => \count($w->posts))->page(1, $cursor);
        $first = $page(100, null);
        self::assertSame(['ann'], array_column($first->items, 'name'));
        self::assertSame(['bob'], array_column($page(200, $first->next)->items, 'name'));
    }

    /** ann: "live" in the section live and "old" in the archived section old; bob, blocked: "none" without section. */
    private function posts(): void
    {
        $this->database->insert($ann = new Writer('ann'), $bob = new Writer('bob', blocked: true));
        $this->database->insert($live = new Section('live'), $old = new Section('old', archived: true));
        $this->database->insert(new Post('live', $ann, $live), new Post('old', $ann, $old), new Post('none', $bob));
    }

    private static function sections(): Filter
    {
        return new Only(Section::class, static fn (Section $s) => !$s->archived);
    }

    private static function notInOld(): Filter
    {
        return new Only(Post::class, static fn (Post $p) => 'old' !== $p->section?->name);
    }

    private static function writers(): Filter
    {
        return new Only(Writer::class, static fn (Writer $w) => !$w->blocked);
    }

    private function post(string $title): Post
    {
        return $this->database->from(Post::class)->where(static fn (Post $p) => $p->title === $title)->include(static fn (Post $p) => $p->section)->first() ?? self::fail();
    }

    private function writer(string $name): Writer
    {
        return $this->database->from(Writer::class)->where(static fn (Writer $w) => $w->name === $name)->first() ?? self::fail();
    }

    /** @return array{?string, int} the section and the views of a post, read without filter */
    private function section(string $title): array
    {
        $post = $this->post($title);

        return [$post->section?->name, $post->views];
    }
}
