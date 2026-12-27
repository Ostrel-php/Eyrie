<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\QueryLogger;
use Eyrie\Tests\Document\Fixtures\Author;
use Eyrie\Tests\Document\Fixtures\Post;
use Eyrie\Tests\Document\Fixtures\Team;
use Eyrie\Tests\Document\Fixtures\Topic;

final class ReferencesIntegrationTest extends DocumentTestCase implements QueryLogger
{
    private DocumentStore $store;
    /** @var list<string> */
    private array $commands = [];

    public function log(string $sql, array $params, float $durationMs): void
    {
        $this->commands[] = $sql;
    }

    public static function setUpBeforeClass(): void
    {
        self::emptyDatabase();
    }

    protected function setUp(): void
    {
        self::emptyCollections('teams', 'authors', 'posts', 'topics');
        $this->store = self::mongo($this);
        $team = new Team(1, 'Owls');
        [$ada, $bob, $eve] = [new Author(1, $team), new Author(2), new Author(3, $team)];
        [$php, $sql, $go] = array_map(static fn (string $id) => new Topic($id), ['php', 'sql', 'go']);
        $this->store->insert(
            $team, $ada, $bob, $eve, $php, $sql, $go,
            new Post(1, 'One', $ada, 5, $bob, [$sql, $php]),
            new Post(2, 'Two', $ada, 9, null, [$php]),
            new Post(3, 'Three', $bob, 7),
        );
        $this->commands = [];
    }

    public function testLoadsAReferenceWithASecondQuery(): void
    {
        $posts = $this->store->from(Post::class)->include(static fn (Post $p) => $p->author->team)->orderBy(static fn (Post $p) => $p->id)->toList();

        self::assertSame(['Owls', 'Owls', null], array_map(static fn (Post $p) => $p->author->team?->name, $posts));
        self::assertSame($posts[0]->author, $posts[1]->author, 'a document is loaded once');
        self::assertCount(3, $this->commands);
        self::assertFalse(new \ReflectionProperty(Post::class, 'reviewer')->isInitialized($posts[0]));
    }

    public function testLoadsTheListsInTheirOrder(): void
    {
        $post = $this->store->from(Post::class)->include(static fn (Post $p) => [$p->topics, $p->reviewer])->orderBy(static fn (Post $p) => $p->id)->first();

        self::assertNotNull($post);
        self::assertSame(['sql', 'php'], array_column($post->topics, 'id'));
        self::assertSame(2, $post->reviewer?->id);
    }

    public function testLoadsTheDocumentsThatReferToAnother(): void
    {
        $authors = $this->store->from(Author::class)
            ->include(static fn (Author $a) => $a->posts, static fn (Post $p) => $p->topics)
            ->include(static fn (Author $a) => [$a->byTitle, $a->reviewed])
            ->orderBy(static fn (Author $a) => $a->id)->toList();

        self::assertSame([[2, 1], [3], []], array_map(static fn (Author $a) => array_column($a->posts, 'id'), $authors));
        self::assertSame(['php'], array_column($authors[0]->posts[0]->topics, 'id'));
        self::assertSame(['One', 'Two'], array_keys($authors[0]->byTitle));
        self::assertSame([null, 1, null], array_map(static fn (Author $a) => $a->reviewed?->id, $authors));
        self::assertCount(5, $this->commands);
    }

    public function testLoadsTheOtherSideOfAList(): void
    {
        $topics = $this->store->from(Topic::class)->include(static fn (Topic $t) => $t->posts)->orderBy(static fn (Topic $t) => $t->id)->toList();

        self::assertSame(['go' => [], 'php' => [1, 2], 'sql' => [1]], array_map(static fn (Topic $t) => array_column($t->posts, 'id'), array_column($topics, null, 'id')));
    }

    public function testLoadsAPartOfACollection(): void
    {
        $min = 6;
        $author = $this->store->from(Author::class)->include(static fn (Author $a) => array_filter($a->posts, static fn (Post $p) => $p->rank > $min))->orderBy(static fn (Author $a) => $a->id)->first();

        self::assertSame([2], array_column($author->posts ?? [], 'id'));
    }

    public function testLoadsTheReferencesOfAForeach(): void
    {
        $teams = [];
        foreach ($this->store->from(Author::class)->includePath('team')->orderByPath('id') as $author) {
            $teams[] = $author->team?->id;
        }

        self::assertSame([1, null, 1], $teams);
    }

    public function testAReferenceToADeletedDocument(): void
    {
        $this->store->delete(new Author(2), new Topic('sql'));
        $query = $this->store->from(Post::class)->orderBy(static fn (Post $p) => $p->id);
        $post = $query->include(static fn (Post $p) => [$p->topics, $p->reviewer])->first();

        self::assertNotNull($post);
        self::assertNull($post->reviewer);
        self::assertSame(['php'], array_column($post->topics, 'id'));
        // what was not loaded is not lost
        $post->title = 'New';
        $this->store->update($post);
        $stored = $this->store->connection->aggregate('posts', [['$match' => ['_id' => 1]]])->toArray()[0] ?? null;
        self::assertIsArray($stored);
        self::assertSame(['New', 2, ['sql', 'php']], [$stored['title'], $stored['reviewer'], $stored['topics']]);

        $post->topics = [];
        try {
            $this->store->update($post);
            self::fail('A list that was not loaded entirely cannot be written');
        } catch (LogicException $e) {
            self::assertStringContainsString('$topics was loaded without some of its documents', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Post::$author cannot be null');
        $query->include(static fn (Post $p) => $p->author)->toList();
    }

    public function testAConditionThroughAReferenceTakesAnotherQuery(): void
    {
        $owls = $this->store->from(Author::class)->where(static fn (Author $a) => 1 === $a->team?->id);
        $posts = $this->store->from(Post::class)->orderBy(static fn (Post $p) => $p->id);

        self::assertSame([1, 2], array_column($posts->where(static fn (Post $p) => \in_array($p->author, $owls->toList(), true))->toList(), 'id'));
        self::assertStringContainsString('"$project" : { "_id" : 1 }', $this->commands[0], 'only the keys are read');
        self::assertSame([3], array_column($posts->where(static fn (Post $p) => !\in_array($p->author, $owls->toList(), true) && $p->rank + 1 > 2)->toList(), 'id'));
        self::assertSame([1], array_column($posts->where(static fn (Post $p) => \in_array($p->author->id + 0, [1], true) && 5 === $p->rank)->toList(), 'id'));
        $topic = new Topic('sql');
        self::assertSame([1], array_column($posts->where(static fn (Post $p) => array_any($p->topics, static fn (Topic $t) => 'sql' === $t->id))->toList(), 'id'));
        self::assertSame([1], array_column($posts->where(static fn (Post $p) => \in_array($topic, $p->topics))->toList(), 'id'));
    }

    public function testRefusesAnInclude(): void
    {
        foreach ([
            [static fn (DocumentStore $s) => $s->from(Author::class)->include(static fn (Author $a) => $a->id), LogicException::class, 'Author::$id is not a reference to a document'],
            [static fn (DocumentStore $s) => $s->from(Author::class)->includePath('nothing'), LogicException::class, '$nothing is not a stored property'],
            [static fn (DocumentStore $s) => $s->from(Author::class)->include(static fn (Author $a) => [$a->team, $a->posts], static fn (Post $p) => $p->topics), LogicException::class, 'can only continue from a single path'],
            [static fn (DocumentStore $s) => $s->from(Author::class)->include(static fn (Author $a) => $a->wrong), MappingException::class, 'Team::$name does not refer to'],
            [static fn (DocumentStore $s) => $s->from(Post::class)->include(static fn (Post $p) => array_filter($p->author, static fn (mixed $a) => 1 === $a)), UntranslatableExpression::class, 'filters a collection: author is a single document'], // @phpstan-ignore argument.type
        ] as [$query, $exception, $message]) {
            try {
                $query($this->store)->toList();
                self::fail($message);
            } catch (\LogicException $e) {
                self::assertInstanceOf($exception, $e);
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testASingleDocumentThatIsNot(): void
    {
        $this->store->from(Post::class)->update(static fn (Post $p) => ['reviewer' => $p->author]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('several Eyrie\Tests\Document\Fixtures\Post refer to the same one');
        $this->store->from(Author::class)->include(static fn (Author $a) => $a->reviewed)->toList();
    }
}
