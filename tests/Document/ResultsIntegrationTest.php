<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Database;
use Eyrie\Document\DocumentQuery;
use Eyrie\Document\DocumentStore;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Order;
use Eyrie\Tests\Document\Fixtures\Orders;
use Eyrie\Tests\Document\Fixtures\Post;
use Eyrie\Tests\Document\Fixtures\Sales;
use Eyrie\Tests\Document\Fixtures\Status;
use Eyrie\Tests\Document\Fixtures\Topic;
use Eyrie\Tests\Fixtures\Category;

/** Projections, groups and elements of lists: MongoDB returns what the closures do in PHP on the same documents. */
final class ResultsIntegrationTest extends DocumentTestCase
{
    private static DocumentStore $store;
    /** @var list<Order> */
    private static array $orders;

    public static function setUpBeforeClass(): void
    {
        self::emptyDatabase();
        self::$store = self::mongo();
        self::$orders = Orders::insert(self::$store);
    }

    /** @return DocumentQuery<Order, Order> */
    private static function orders(): DocumentQuery
    {
        return self::$store->from(Order::class);
    }

    /** @return list<array{Line, Order}> */
    private static function lines(): array
    {
        return array_merge(...array_map(static fn (Order $o) => array_map(static fn (Line $l) => [$l, $o], $o->lines), self::$orders));
    }

    /**
     * groupBy() in PHP.
     *
     * @template T
     * @template K
     * @template S
     *
     * @param list<T>                           $rows
     * @param \Closure(T): K                    $key
     * @param \Closure(K, non-empty-list<T>): S $result
     *
     * @return list<S>
     */
    private static function grouped(array $rows, \Closure $key, \Closure $result): array
    {
        $keys = $groups = [];
        foreach ($rows as $row) {
            $id = serialize($key($row));
            $keys[$id] = $key($row);
            $groups[$id][] = $row;
        }
        // null first: PHP says that it equals 0
        $order = static fn (mixed $key) => array_map(static fn (mixed $value) => [null !== $value, $value], \is_array($key) ? array_values($key) : [$key]);
        uasort($keys, static fn (mixed $a, mixed $b) => $order($a) <=> $order($b));

        return array_map(static fn (string $id) => $result($keys[$id], $groups[$id]), array_keys($keys));
    }

    public function testSelectsWhatTheClosureReturns(): void
    {
        $suffix = '!';
        $all = \count(self::$orders) > 0;
        foreach ([
            static fn (Order $o) => $o->note,
            static fn (Order $o) => $o->status,
            static fn (Order $o) => $o->customer?->id,
            static fn (Order $o) => ['number' => $o->number.$suffix, 'zip' => $o->billing?->zip, 'suffix' => $suffix, 'none' => null, 'yes' => true, 'n' => 1],
            static fn (Order $o) => [$o->total * 2, \count($o->lines), $o->paid ? 'paid' : 'open', $o->discount ?? 0],
            static fn (Order $o) => ['big' => $all || $o->total > 5, 'none' => $all && $o->total > 5, 'any' => !$all || $o->total > 5],
        ] as $projection) {
            self::assertSame(array_map($projection, self::$orders), self::orders()->orderBy(static fn (Order $o) => $o->id)->select($projection)->toList());
        }
        foreach ([
            static fn (Order $o) => $o->createdAt,
            static fn (Order $o) => ['to' => $o->billing, 'lines' => $o->lines, 'tags' => $o->tags],
            static fn (Order $o) => new Address($o->shipping->city, zip: $o->number),
        ] as $projection) {
            self::assertEquals(array_map($projection, self::$orders), self::orders()->orderBy(static fn (Order $o) => $o->id)->select($projection)->toList());
        }
    }

    public function testOnlyTheSelectedFieldsAreSent(): void
    {
        self::assertSame(['aggregate' => 'orders', 'pipeline' => [['$project' => ['_id' => 0, 'c0' => '$number']]]], self::orders()->select(static fn (Order $o) => $o->number)->toCommand());
    }

    public function testKeepsOneOfTheEqualResults(): void
    {
        $billing = self::orders()->select(static fn (Order $o) => $o->billing?->city)->distinct();

        self::assertSame([null, 'Paris', 'Rome'], $billing->orderBy(static fn (Order $o) => $o->billing?->city)->toList());
        self::assertSame(['Rome', 'Paris'], $billing->orderByDescending(static fn (Order $o) => $o->billing?->city)->take(2)->toList());
        self::assertSame(3, $billing->count());
        self::assertSame(2, $billing->skip(1)->count());
        self::assertCount(1, self::orders()->select(static fn (Order $o) => 'same')->distinct()->toList());
        self::assertSame(array_values(array_unique(array_map(static fn (Order $o) => $o->shipping->city.$o->total, self::sorted()))), self::orders()->orderBy(static fn (Order $o) => $o->total + 1)->orderBy(static fn (Order $o) => $o->id)->select(static fn (Order $o) => $o->shipping->city.$o->total)->distinct()->toList());
    }

    /** @return list<Order> by total, then by key */
    private static function sorted(): array
    {
        $orders = self::$orders;
        usort($orders, static fn (Order $a, Order $b) => [$a->total, $a->id] <=> [$b->total, $b->id]);

        return $orders;
    }

    public function testGroupsAsPhp(): void
    {
        self::assertGroups(static fn (Order $o) => $o->shipping->city, static fn (string $city, array $orders) => ['city' => $city, 'orders' => \count($orders), 'total' => array_sum(array_column($orders, 'total'))]);
        self::assertGroups(static fn (Order $o) => $o->billing?->city, static fn (?string $city, array $orders) => $city);
        self::assertGroups(static fn (Order $o) => [$o->paid, 'rank' => $o->discount], static fn (array $key, array $orders) => ['paid' => $key[0], 'rank' => $key['rank'], 'average' => array_sum(array_map(static fn (Order $o) => $o->total * 2, $orders)) / \count($orders) + 0.5]);
        self::assertGroups(static fn (Order $o) => $o->createdAt->format('Y-m'), static fn (string $month, array $orders) => [$month, max(array_map(static fn (Order $o) => $o->total, $orders)), min(array_map(static fn (Order $o) => \count($o->lines), $orders))]);
    }

    /**
     * @template K
     * @template S
     *
     * @param \Closure(Order): K                    $key
     * @param \Closure(K, non-empty-list<Order>): S $result
     */
    private static function assertGroups(\Closure $key, \Closure $result): void
    {
        self::assertSame(self::grouped(self::$orders, $key, $result), self::orders()->groupBy($key, $result)->toList());
    }

    public function testTheClosuresThatFollowReceiveTheResultOfTheGroup(): void
    {
        $min = 3;
        $groups = self::orders()->where(static fn (Order $o) => $o->total > 0)
            ->groupBy(static fn (Order $o) => $o->billing?->city, static fn (?string $city, array $orders) => new Sales($city, \count($orders), array_sum(array_column($orders, 'total'))));
        $all = $groups->toList();

        self::assertSame([null, 'Paris', 'Rome'], array_column($all, 'city'));
        self::assertSame(\count(array_filter(self::$orders, static fn (Order $o) => $o->total > 0)), array_sum(array_column($all, 'orders')));
        usort($all, static fn (Sales $a, Sales $b) => $b->total <=> $a->total);
        self::assertEquals($all, $groups->orderByDescending(static fn (Sales $s) => $s->total)->toList());
        self::assertEquals(\array_slice($all, 1, 1), $groups->orderByDescending(static fn (Sales $s) => $s->total)->skip(1)->take(1)->toList());
        self::assertSame('Paris', $groups->where(static fn (Sales $s) => 'Paris' === $s->city && $s->orders > $min)->first()?->city);
        self::assertSame(2, $groups->where(static fn (Sales $s) => null !== $s->city)->count());
        self::assertSame(\count(Status::cases()), self::orders()->groupBy(static fn (Order $o) => $o->status, static fn (Status $status, array $orders) => \count($orders))->where(static fn (int $n) => $n > 1)->orderBy(static fn (int $n) => $n)->count());
    }

    public function testReadsTheElementsOfAList(): void
    {
        $minimum = 3;
        $elements = self::orders()->orderBy(static fn (Order $o) => $o->id)->elements(static fn (Order $o) => $o->lines);
        foreach ([
            static fn (Line $l) => 'A' === $l->sku,
            static fn (Line $l) => $l->quantity > $l->minimum && 'fragile' === $l->comment,
            static fn (Line $l, Order $o) => $o->paid && $l->quantity > $minimum,
            static fn (Line $l, Order $o) => $o->paid || 'B' === $l->sku,
            static fn (Line $l, Order $o) => !($o->total > $l->quantity),
            static fn (Line $l, Order $o) => \in_array(5, $l->marks, true) && array_any($o->tags, static fn (string $t) => 'php' === $t),
        ] as $condition) {
            $expected = array_values(array_filter(self::lines(), static fn (array $line) => $condition(...$line)));
            $query = $elements->where($condition);

            self::assertNotEmpty($expected);
            self::assertEquals(array_column($expected, 0), $query->toList(), (string) json_encode($query->toCommand()));
            self::assertSame(\count($expected), $query->count());
            self::assertSame(
                array_map(static fn (array $line) => ['id' => $line[1]->id, 'sku' => $line[0]->sku], $expected),
                $query->select(static fn (Line $l, Order $o) => ['id' => $o->id, 'sku' => $l->sku])->toList(),
            );
        }
        self::assertEquals(array_column(self::lines(), 0), iterator_to_array($elements));
        self::assertTrue($elements->any(static fn (Line $l) => 'B' === $l->sku));
        self::assertFalse($elements->any(static fn (Line $l) => 'nothing' === $l->sku));
    }

    public function testComputesOnTheElements(): void
    {
        $elements = self::orders()->elements(static fn (Order $o) => $o->lines);
        $quantities = array_map(static fn (array $line) => $line[0]->quantity, self::lines());

        self::assertSame(array_sum($quantities), $elements->sum(static fn (Line $l) => $l->quantity));
        self::assertSame(array_sum($quantities) / \count($quantities), $elements->average(static fn (Line $l) => $l->quantity));
        self::assertSame(['$total', 'É'], [$elements->min(static fn (Line $l) => $l->sku), $elements->max(static fn (Line $l) => $l->sku)]);

        $lines = array_column(self::lines(), 0);
        $expected = self::grouped($lines, static fn (Line $l) => $l->sku, static fn (string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity')), 'total' => array_sum(array_map(static fn (Line $l) => $l->price * $l->quantity, $lines))]);
        $groups = $elements->groupBy(static fn (Line $l) => $l->sku, static fn (string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity')), 'total' => array_sum(array_map(static fn (Line $l) => $l->price * $l->quantity, $lines))]);
        self::assertSame($expected, $groups->toList());
        usort($expected, static fn (array $a, array $b) => $b['sold'] <=> $a['sold']);
        self::assertSame(\array_slice($expected, 0, 2), $groups->orderByDescending(static fn (array $r) => $r['sold'])->take(2)->toList());
    }

    public function testReadsTheElementsWithoutFields(): void
    {
        $tags = array_merge(...array_column(self::$orders, 'tags'));
        $elements = self::orders()->orderBy(static fn (Order $o) => $o->id)->elements(static fn (Order $o) => $o->tags);

        self::assertSame($tags, $elements->toList());
        self::assertSame(['$x', 'PHP', 'go', 'php', 'sql'], $elements->distinct()->orderBy(static fn (string $t) => $t)->toList());
        self::assertSame(array_values(array_filter($tags, static fn (string $t) => 'go' !== $t && $t > 'a')), $elements->where(static fn (string $t) => 'go' !== $t && $t > 'a')->toList());
        self::assertSame(self::orders()->where(static fn (Order $o) => \in_array('go', $o->tags, true))->count(), $elements->where(static fn (string $t) => 'go' === $t)->count());
    }

    public function testAConditionOnTheElementsUsesTheIndexOfTheList(): void
    {
        $command = self::orders()->elements(static fn (Order $o) => $o->lines)->where(static fn (Line $l, Order $o) => 'A' === $l->sku && $l->quantity > $l->minimum && $o->paid)->toCommand();

        self::assertSame(['$match' => ['$and' => [['paid' => ['$eq' => true]], ['lines' => ['$elemMatch' => ['sku' => ['$eq' => 'A']]]]]]], $command['pipeline'][0]);

        $command = self::orders()->elements(static fn (Order $o) => $o->tags)->where(static fn (string $t) => 'go' === $t)->toCommand();
        self::assertSame(['$match' => ['tags' => ['$elemMatch' => ['$eq' => 'go']]]], $command['pipeline'][0]);
    }

    public function testAQueryComparesWhatItSelects(): void
    {
        $ids = self::orders()->where(static fn (Order $o) => $o->total > 18);
        $customers = $ids->select(static fn (Order $o) => $o->customer?->id);
        $expected = array_filter(self::$orders, static fn (Order $o) => 1 === $o->customer?->id);

        self::assertSame(\count($expected), self::orders()->where(static fn (Order $o) => \in_array($o->customer?->id, $customers->where(static fn (Order $c) => 1 === $c->customer?->id)->toList(), true))->count());
    }

    public function testAQueryReadsAnotherDatabase(): void
    {
        $sqlite = new Database(new \PDO('sqlite::memory:'), self::cacheDir());
        $sqlite->execute('CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, parent_id INTEGER)', []);
        $sqlite->execute("INSERT INTO categories (id, name) VALUES (1, 'Paris'), (2, 'Oslo')", []);
        $categories = $sqlite->from(Category::class);
        $cities = self::orders()->select(static fn (Order $o) => $o->shipping->city)->distinct();

        self::assertSame([1], array_column($categories->where(static fn (Category $c) => \in_array($c->name, $cities->toList(), true))->toList(), 'id'));
        $names = $categories->select(static fn (Category $c) => $c->name);
        self::assertSame(\count(array_filter(self::$orders, static fn (Order $o) => 'Paris' === $o->shipping->city)), self::orders()->where(static fn (Order $o) => \in_array($o->shipping->city, $names->toList(), true))->count());
    }

    public function testRefusesWhatHasNoMeaning(): void
    {
        $lines = static fn (Order $o) => $o->lines;
        $key = static fn (Order $o) => $o->shipping->city;
        $count = static fn (string $city, array $orders) => \count($orders);
        foreach ([
            [static fn () => self::$store->from(Post::class)->select(static fn (Post $p) => $p->topics)->toList(), UntranslatableExpression::class, 'A list of references cannot be selected'],
            [static fn () => self::orders()->select(static fn (Order $o) => $o->customer)->toList(), UntranslatableExpression::class, 'A document cannot be selected in another one'],
            [static fn () => self::orders()->elements(static fn (Order $o) => $o->data)->toList(), UntranslatableExpression::class, 'elements() needs a list with #[ListOf]'],
            [static fn () => self::orders()->distinct()->elements($lines)->toList(), LogicException::class, 'distinct() goes after elements()'],
            [static fn () => self::orders()->take(1)->groupBy($key, $count)->toList(), LogicException::class, 'go after groupBy()'],
            [static fn () => self::orders()->distinct()->groupBy($key, $count)->toList(), LogicException::class, 'distinct() cannot be used with groupBy()'],
            [static fn () => self::orders()->groupBy(static fn (Order $o) => $o->shipping, static fn (Address $a, array $orders) => \count($orders))->toList(), UntranslatableExpression::class, 'cannot be the key of groupBy()'],
            [static fn () => self::orders()->groupBy($key, static fn (string $city, array $orders) => $city[1])->toList(), UntranslatableExpression::class, 'is a single value, and not an array'],
            [static fn () => self::orders()->groupBy($key, static fn (string $city, array $orders) => max(array_column($orders, 'lines')))->toList(), UntranslatableExpression::class, 'cannot compute the max of a list'],
            [static fn () => self::orders()->groupBy($key, static fn (string $city, array $orders) => ['n' => \count($orders)])->where(static fn (array $r) => 1 === $r['total'])->toList(), UntranslatableExpression::class, 'total is not computed by the server'], // @phpstan-ignore offsetAccess.notFound
        ] as [$query, $exception, $message]) {
            try {
                $query();
                self::fail($message);
            } catch (\LogicException $e) {
                self::assertInstanceOf($exception, $e, $e->getMessage());
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $topics = self::$store->from(Post::class)->elements(static fn (Post $p) => $p->topics);
        self::assertSame([], $topics->groupBy(static fn (Topic $t) => $t->id, static fn (string $id, array $posts) => $id)->toList());

        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage('The elements are references to documents');
        $topics->where(static fn (Topic $t) => 'php' === $t->id)->toList();
    }
}
