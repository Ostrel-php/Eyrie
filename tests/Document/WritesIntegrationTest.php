<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\RuntimeException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Exception\WriteConflictException;
use Eyrie\QueryLogger;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Article;
use Eyrie\Tests\Document\Fixtures\Customer;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Product;
use MongoDB\Driver\Exception\BulkWriteException;
use PHPUnit\Framework\Attributes\DataProvider;

final class WritesIntegrationTest extends DocumentTestCase
{
    private DocumentStore $store;

    public static function setUpBeforeClass(): void
    {
        self::emptyDatabase();
        $connection = self::mongo()->connection;
        $connection->command(['createIndexes' => 'products', 'indexes' => [['key' => ['shop' => 1, 'sku' => 1], 'name' => 'shop_sku', 'unique' => true]]]);
        $connection->command(['createIndexes' => 'articles', 'indexes' => [['key' => ['title' => 1], 'name' => 'title', 'unique' => true]]]);
    }

    protected function setUp(): void
    {
        self::emptyCollections('articles', 'customers', 'products');
        $this->store = self::mongo();
    }

    private function article(string $title = 'One'): Article
    {
        $article = new Article($title);
        $article->tags = ['php', '$x'];
        $article->lines = [new Line('A', 2), new Line('B', 5, comment: 'fragile')];
        $article->place = new Address('Paris', '75001');
        $this->store->insert($article);

        return $article;
    }

    private function reload(Article $article): Article
    {
        $id = $article->id;

        return $this->store->from(Article::class)->where(static fn (Article $a) => $a->id === $id)->first() ?? self::fail('Not found');
    }

    private static function refuse(): void
    {
        throw new \DomainException('No');
    }

    /** @return array<mixed> the document as it is stored */
    private function stored(string $collection = 'articles'): array
    {
        $document = $this->store->connection->aggregate($collection, [])->toArray()[0] ?? null;

        return \is_array($document) ? $document : self::fail('No document');
    }

    public function testInsertGivesTheKeyAndTheVersion(): void
    {
        $article = $this->article();

        self::assertSame(1, $article->version);
        $stored = $this->stored();
        self::assertSame(['_id', 'v', 'place', 'tags', 'lines', 'views', 'score', 'title'], array_keys($stored));
        self::assertEquals($article->id, $stored['_id']);
        unset($article->author); // a reference is not loaded
        self::assertEquals($article, $this->reload($article));
    }

    public function testInsertsDocumentsThatReferToEachOther(): void
    {
        $article = new Article('One');
        $article->author = new Customer(7);
        $this->store->insert($article, $article->author, $article);

        self::assertSame(1, $this->store->from(Article::class)->where(static fn (Article $a) => 7 === $a->author?->id)->count());
        self::assertSame(1, $this->store->from(Customer::class)->count());
    }

    public function testInsertsAllTheDocumentsOrNone(): void
    {
        try {
            $this->store->insert(new Article('One'), new Article('Two'), new Article('One'));
            self::fail('The title is unique');
        } catch (BulkWriteException $e) {
            self::assertSame(11000, $e->getCode());
        }
        self::assertSame(0, $this->store->from(Article::class)->count());
    }

    public function testRefusesAnIncompleteDocument(): void
    {
        $line = new \ReflectionClass(Line::class)->newInstanceWithoutConstructor();
        $article = new Article('One');
        $article->lines = [$line];
        foreach ([
            [new \ReflectionClass(Product::class)->newInstanceWithoutConstructor(), 'Product::$sku is not initialized'],
            [$article, 'Article::$lines: Eyrie\Tests\Document\Fixtures\Line::$sku is not initialized'],
        ] as [$document, $message]) {
            try {
                $this->store->insert($document);
                self::fail($message);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('only a key of the type ObjectId is generated');
        $this->store->insert(new \ReflectionClass(Customer::class)->newInstanceWithoutConstructor());
    }

    public function testUpdateKeepsTheFieldsThatTheClassDoesNotKnow(): void
    {
        $article = $this->article();
        $this->store->connection->update('articles', [['q' => [], 'u' => ['$set' => ['legacy' => 5]]]]);

        $article = $this->reload($article);
        $article->subtitle = 'Two';
        $article->place = null;
        $this->store->update($article);

        self::assertSame(2, $article->version);
        $stored = $this->stored();
        self::assertSame([5, 'Two', 2, false], [$stored['legacy'], $stored['subtitle'], $stored['v'], \array_key_exists('place', $stored)]);
    }

    public function testAReferenceThatIsNotLoadedIsKept(): void
    {
        $article = new Article('One');
        $article->author = new Customer(7);
        $this->store->insert($article);
        $this->store->update($this->reload($article));

        self::assertSame(7, $this->stored()['author']);
    }

    public function testAStaleDocumentIsRefused(): void
    {
        $article = $this->article();
        $other = $this->reload($article);
        $this->store->update($article);

        foreach ([fn () => $this->store->update($other), fn () => $this->store->delete($other)] as $write) {
            try {
                $write();
                self::fail('The version changed');
            } catch (StaleEntityException $e) {
                self::assertSame($other, $e->entity);
                self::assertStringContainsString((string) $article->id, $e->getMessage());
            }
        }
        self::assertSame(1, $other->version);
        $this->store->delete($article);
        self::assertFalse($this->store->from(Article::class)->any());
    }

    public function testSeveralDocumentsAreUpdatedOrNone(): void
    {
        [$one, $two] = [$this->article(), $this->article('Two')];
        $this->store->update($this->reload($two));
        $one->views = 5;

        try {
            $this->store->update($one, $two);
            self::fail('The second one is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame(1, $one->version, 'its version is put back');
        self::assertSame(0, $this->reload($one)->views);
    }

    public function testADocumentWithoutVersionCanBeMissing(): void
    {
        $this->store->update(new Customer(1));
        $this->store->delete(new Customer(1), new Customer(2));

        self::assertSame(0, $this->store->from(Customer::class)->count());
    }

    public function testTrackWritesWhatChanged(): void
    {
        $logger = new class implements QueryLogger {
            /** @var list<string> */
            public array $commands = [];

            public function log(string $sql, array $params, float $durationMs): void
            {
                $this->commands[] = $sql;
            }
        };
        $this->article();
        $store = self::mongo($logger);
        $article = $store->from(Article::class)->first() ?? self::fail('Not found');
        $tracker = $store->track($article);
        self::assertSame(0, $tracker->save());
        self::assertCount(1, $logger->commands, 'only the query');

        $article->place = new Address('Paris', '75001');
        self::assertSame(0, $tracker->save(), 'an equal object is not a change');
        $article->lines[] = new Line('C', 1);
        $article->subtitle = 'Two';
        self::assertSame(1, $tracker->save());
        self::assertSame(0, $tracker->save());

        self::assertCount(2, $logger->commands);
        self::assertStringContainsString('"update" : "articles"', $logger->commands[1]);
        self::assertStringNotContainsString('views', $logger->commands[1]);
        self::assertSame([3, 'Two', 2], [\count($this->reload($article)->lines), $this->reload($article)->subtitle, $article->version]);
    }

    public function testTrackSavesSeveralDocumentsOrNone(): void
    {
        [$one, $two] = [$this->article(), $this->article('Two')];
        $tracker = $this->store->track($one, $two);
        $this->store->update($this->reload($two));
        [$one->views, $two->views] = [5, 6];

        try {
            $tracker->save();
            self::fail('The second one is stale');
        } catch (StaleEntityException) {
        }
        self::assertSame(0, $this->reload($one)->views);
        $two->version = 2;
        self::assertSame(2, $tracker->save(), 'the changes are still to write');
        self::assertSame([5, 6], [$this->reload($one)->views, $this->reload($two)->views]);
    }

    public function testTransaction(): void
    {
        $result = $this->store->transaction(static function (DocumentStore $store): int {
            $store->insert(new Customer(1));
            $store->transaction(static fn () => $store->insert(new Customer(2), new Customer(3)));

            return $store->from(Customer::class)->count();
        });
        self::assertSame([3, 3], [$result, $this->store->from(Customer::class)->count()]);

        try {
            $this->store->transaction(static function (DocumentStore $store): void {
                $store->from(Customer::class)->delete();
                self::refuse();
            });
            self::fail('The exception is thrown again');
        } catch (\DomainException) {
        }
        self::assertSame(3, $this->store->from(Customer::class)->count());
    }

    public function testAFailureInATransactionCancelsIt(): void
    {
        $this->store->insert(new Customer(1));
        foreach ([
            static fn (DocumentStore $store) => $store->insert(new Customer(1)),
            static fn (DocumentStore $store) => $store->transaction(self::refuse(...)),
        ] as $failure) {
            foreach ([static fn () => null, static fn (DocumentStore $store) => $store->from(Customer::class)->count()] as $next) {
                try {
                    $this->store->transaction(static function (DocumentStore $store) use ($failure, $next): void {
                        $store->insert(new Customer(2));
                        try {
                            $failure($store);
                        } catch (\Throwable) {
                        }
                        $next($store);
                    });
                    self::fail('The transaction is cancelled');
                } catch (RuntimeException $e) {
                    self::assertStringContainsString('MongoDB has no savepoint', $e->getMessage());
                }
                self::assertSame(1, $this->store->from(Customer::class)->count());
            }
        }
    }

    public function testTwoTransactionsThatChangeTheSameDocument(): void
    {
        $this->store->insert(new Customer(1, 'Ada'));
        $other = self::mongo();

        try {
            $this->store->transaction(static function (DocumentStore $store) use ($other): void {
                $store->from(Customer::class)->count();
                $other->update(new Customer(1, 'Bob'));
                $store->update(new Customer(1, 'Eve'));
            });
            self::fail('The document was changed');
        } catch (WriteConflictException $e) {
            self::assertStringContainsString('run it again', $e->getMessage());
        }
        self::assertSame('Bob', $this->store->from(Customer::class)->first()?->name);
        $this->store->transaction(static fn (DocumentStore $store) => $store->update(new Customer(1, 'Eve')));
        self::assertSame(['Eve'], array_column($this->store->from(Customer::class)->toList(), 'name'));
    }

    public function testUpsert(): void
    {
        $known = new Product('a', 5);
        $this->store->insert($known);
        [$a, $b] = [new Product('a', 7), new Product('b')];
        $this->store->upsert(static fn (Product $p) => [$p->shop, $p->sku], $a, $b);

        self::assertEquals($known->id, $a->id);
        $prices = [];
        foreach ($this->store->from(Product::class)->orderBy(static fn (Product $p) => $p->sku)->toList() as $product) {
            $prices[$product->sku] = [$product->price, (string) $product->id];
        }
        self::assertSame(['a' => [7, (string) $a->id], 'b' => [null, (string) $b->id]], $prices);

        $this->store->upsert(static fn (Product $p) => [$p->sku, $p->shop], new Product('a'));
        self::assertNull($this->store->from(Product::class)->where(static fn (Product $p) => 'a' === $p->sku)->first()?->price);
    }

    public function testInsertMissing(): void
    {
        $this->store->insert($known = new Product('a', 5));
        [$a, $b] = [new Product('a', 7), new Product('b', 8)];
        $this->store->insertMissing(static fn (Product $p) => [$p->shop, $p->sku], $a, $b);

        self::assertEquals($known->id, $a->id);
        self::assertSame([5, 8], array_column($this->store->from(Product::class)->orderBy(static fn (Product $p) => $p->sku)->toList(), 'price'));

        $this->store->insertMissing(static fn (Customer $c) => $c->id, new Customer(1, 'Ada'));
        $this->store->insertMissing(static fn (Customer $c) => $c->id, new Customer(1, 'Bob'));
        self::assertSame('Ada', $this->store->from(Customer::class)->first()?->name);
        $this->store->upsert(static fn (Customer $c) => $c->id, new Customer(1, 'Bob'));
        self::assertSame('Bob', $this->store->from(Customer::class)->first()?->name);
    }

    public function testRefusesAnUpsert(): void
    {
        foreach ([
            [fn () => $this->store->upsert(static fn (Product $p) => $p->sku, new Product('a')), '$sku is neither the key nor a #[Unique]'],
            [fn () => $this->store->upsert(static fn (Article $a) => $a->title, new Article('a')), 'has a #[Version]'],
            [fn () => $this->store->upsert(static fn (Product $p) => [$p->shop, $p->sku], new Product('a'), new Product('a')), 'have the same key'],
            [fn () => $this->store->upsert(static fn (Product $p) => $p->id, new Product('a')), '$id has no value'],
        ] as [$write, $message]) {
            try {
                $write();
                self::fail($message);
            } catch (LogicException|InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->store->upsert(static fn (Product $p) => $p->sku);
    }

    /**
     * @param \Closure(Article): array<string, mixed> $values
     * @param array<string, mixed>                    $expected
     */
    #[DataProvider('newValues')]
    public function testUpdatesWithoutLoading(\Closure $values, array $expected): void
    {
        $article = $this->article();
        self::assertSame(1, $this->store->from(Article::class)->where(static fn (Article $a) => 'One' === $a->title)->update($values));

        $updated = $this->reload($article);
        self::assertSame(2, $updated->version);
        foreach ($expected as $property => $value) {
            self::assertEquals($value, $updated->$property);
        }
        // what PHP computes with the same closure
        foreach ($values($article) as $property => $value) {
            self::assertEquals($value, $updated->$property);
        }
    }

    /** @return iterable<string, array{\Closure(Article): array<string, mixed>, array<string, mixed>}> */
    public static function newValues(): iterable
    {
        $tag = '$title';
        $old = 'php';
        $more = [3 => 'a', 7 => 'b'];
        $none = null;
        $two = 2;
        $line = new Line('C', 9);

        yield 'number' => [static fn (Article $a) => ['views' => $a->views + $two, 'score' => $a->views + 1], ['views' => 2, 'score' => 1.0]];
        yield 'text' => [static fn (Article $a) => ['title' => $a->title.' '.$tag, 'subtitle' => '$title'], ['title' => 'One $title', 'subtitle' => '$title']];
        yield 'null' => [static fn (Article $a) => ['subtitle' => $none, 'place' => null], ['subtitle' => null, 'place' => null]];
        yield 'choice' => [static fn (Article $a) => ['subtitle' => $a->subtitle ?? $a->title, 'views' => $a->views > 0 ? 1 : $two], ['subtitle' => 'One', 'views' => 2]];
        yield 'add to a list' => [static fn (Article $a) => ['tags' => [...$a->tags, $tag]], ['tags' => ['php', '$x', '$title']]];
        yield 'add a list, first' => [static fn (Article $a) => ['tags' => [$tag, ...array_values($more), ...$a->tags]], ['tags' => ['$title', 'a', 'b', 'php', '$x']]];
        yield 'remove from a list' => [static fn (Article $a) => ['tags' => array_values(array_filter($a->tags, static fn (string $t) => $t !== $old))], ['tags' => ['$x']]];
        yield 'add once' => [static fn (Article $a) => ['tags' => \in_array($old, $a->tags, true) ? $a->tags : [...$a->tags, $old]], ['tags' => ['php', '$x']]];
        yield 'replace an element' => [static fn (Article $a) => ['lines' => [...array_filter($a->lines, static fn (Line $l) => 'B' !== $l->sku), $line]], ['lines' => [new Line('A', 2), new Line('C', 9)]]];
        yield 'computed element' => [static fn (Article $a) => ['lines' => [...$a->lines, new Line($a->title, $a->views + 1, 1, 2.5, $none, [])]], []];
        yield 'object' => [static fn (Article $a) => ['place' => new Address($a->title, null)], ['place' => new Address('One')]];
        yield 'given object' => [static fn (Article $a) => ['place' => new Address('Rome')], ['place' => new Address('Rome')]];
        yield 'sums' => [static fn (Article $a) => ['views' => array_sum(array_map(static fn (Line $l) => $l->quantity * $l->minimum, $a->lines)) + \count(array_filter($a->lines, static fn (Line $l) => 'A' === $l->sku))], ['views' => 8]];
        yield 'sum of a column' => [static fn (Article $a) => ['score' => array_sum(array_column($a->lines, 'price'))], ['score' => 3.0]];
    }

    public function testChangesAReference(): void
    {
        $customer = new Customer(7);
        $this->article();
        $this->store->from(Article::class)->update(static fn (Article $a) => ['author' => $customer]);

        self::assertSame(7, $this->stored()['author']);
    }

    public function testAddsToAListThatDoesNotExistYet(): void
    {
        $this->article();
        $this->store->connection->update('articles', [['q' => [], 'u' => ['$unset' => ['tags' => true]]]]);
        $this->store->from(Article::class)->update(static fn (Article $a) => ['tags' => [...$a->tags, 'new']]);

        self::assertSame(['new'], $this->stored()['tags']);
    }

    /** @param \Closure(Article): mixed $values */
    #[DataProvider('refusedValues')]
    public function testRefusesANewValue(\Closure $values, string $message): void
    {
        try {
            $this->store->from(Article::class)->update($values); // @phpstan-ignore argument.type
            self::fail($message);
        } catch (UntranslatableExpression|InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return iterable<string, array{\Closure(Article): mixed, string}> */
    public static function refusedValues(): iterable
    {
        $none = null;
        $half = 1.5;
        $five = 5;

        yield 'not an array' => [static fn (Article $a) => $a->views + 1, 'update() expects an array'];
        yield 'unknown property' => [static fn (Article $a) => ['nothing' => 1], 'is not stored in the document'];
        yield 'key' => [static fn (Article $a) => ['id' => $a->id], 'the key of a document never changes'];
        yield 'null' => [static fn (Article $a) => ['title' => null], 'a null cannot be stored here'];
        yield 'captured null' => [static fn (Article $a) => ['title' => $none], 'Article::$title: a null cannot be stored here'];
        yield 'captured null in a computation' => [static fn (Article $a) => ['views' => $a->views + $none], 'a null cannot be stored here'];
        yield 'computed null' => [static fn (Article $a) => ['title' => $a->subtitle], 'give another one with ??'];
        yield 'fraction' => [static fn (Article $a) => ['views' => $a->views * $half], 'int expected, float given'];
        yield 'division' => [static fn (Article $a) => ['views' => $a->views / 2], 'it is a number'];
        yield 'other type' => [static fn (Article $a) => ['title' => $a->views], 'it is a int'];
        yield 'other list' => [static fn (Article $a) => ['tags' => $a->lines], 'it is a list'];
        yield 'other element' => [static fn (Article $a) => ['tags' => [...$a->tags, $five]], 'string expected, int given'];
        yield 'holes in the keys' => [static fn (Article $a) => ['tags' => array_filter($a->tags, static fn (string $t) => 'php' !== $t)], 'write array_values(array_filter(...))'];
        yield 'keys in a list' => [static fn (Article $a) => ['tags' => ['a' => $a->title]], 'A new list has no keys'];
        yield 'other object' => [static fn (Article $a) => ['title' => new Address($a->title)], 'cannot be given a new'];
        yield 'incomplete object' => [static fn (Article $a) => ['place' => new Address($a->title)], 'needs new Address() with every argument'];
    }

    public function testRefusesToLimitAWrite(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delete() changes every matching document');

        $this->store->from(Article::class)->take(5)->delete();
    }

    public function testDeletesTheMatchingDocuments(): void
    {
        $this->store->insert(new Customer(1), new Customer(2, country: 'IT'), new Customer(3));

        self::assertSame(2, $this->store->from(Customer::class)->where(static fn (Customer $c) => 'FR' === $c->country)->delete());
        self::assertSame([2], array_column($this->store->from(Customer::class)->toList(), 'id'));
    }
}
