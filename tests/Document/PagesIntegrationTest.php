<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentQuery;
use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidCursorException;
use Eyrie\Exception\LogicException;
use Eyrie\Results;
use Eyrie\Tests\Document\Fixtures\Order;
use Eyrie\Tests\Document\Fixtures\Orders;
use PHPUnit\Framework\Attributes\DataProvider;

final class PagesIntegrationTest extends DocumentTestCase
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

    /** @return iterable<string, array{0: \Closure(): DocumentQuery<Order, Order>, 1?: true}> */
    public static function orderings(): iterable
    {
        yield 'key' => [static fn () => self::orders()];
        yield 'key, descending' => [static fn () => self::orders()->orderByDescending(static fn (Order $o) => $o->id)];
        yield 'equal values' => [static fn () => self::orders()->orderBy(static fn (Order $o) => $o->total)];
        yield 'null values' => [static fn () => self::orders()->orderBy(static fn (Order $o) => $o->discount)->orderByDescending(static fn (Order $o) => $o->paidAt), true];
        yield 'null values, descending' => [static fn () => self::orders()->orderByDescending(static fn (Order $o) => $o->billing?->zip), true];
        yield 'computed value' => [static fn () => self::orders()->where(static fn (Order $o) => $o->paid)->orderByDescending(static fn (Order $o) => $o->total * 2 + \count($o->lines))->orderBy(static fn (Order $o) => $o->createdAt)];
    }

    /** @param \Closure(): DocumentQuery<Order, Order> $order */
    #[DataProvider('orderings')]
    public function testThePagesFollowEachOther(\Closure $order, bool $isDescending = false): void
    {
        $query = $order();
        $byKey = $isDescending ? $query->orderByDescending(static fn (Order $o) => $o->id) : $query->orderBy(static fn (Order $o) => $o->id);
        $all = array_column($byKey->toList(), 'id');
        $pages = $cursors = [];
        $cursor = null;
        do {
            $page = $query->page(37, $cursor);
            $pages[] = array_column($page->items, 'id');
            $cursors[] = $page->previous;
            $cursor = $page->next;
        } while (null !== $cursor);

        self::assertSame($all, array_merge(...$pages));
        self::assertNull($cursors[0]);
        for ($i = \count($pages) - 1; 0 < $i; --$i) {
            $page = $query->page(37, $cursors[$i]);
            self::assertSame($pages[$i - 1], array_column($page->items, 'id'));
            self::assertNotNull($page->next);
            self::assertSame(1 === $i, null === $page->previous);
        }
    }

    public function testAPageOfAProjection(): void
    {
        $query = self::orders()->orderBy(static fn (Order $o) => $o->id)->select(static fn (Order $o) => $o->number);
        $first = $query->page(2);

        self::assertSame(['N1', 'N2'], $first->items);
        self::assertSame(['N3', 'N4'], $query->page(2, $first->next)->items);
        self::assertSame([], $query->where(static fn (Order $o) => $o->id < 0)->page(2)->items);
    }

    public function testRefusesACursorThatIsNotOne(): void
    {
        $query = self::orders()->orderBy(static fn (Order $o) => $o->total);
        $cursor = (string) $query->page(5)->next;
        $forged = static function (string $position) use ($cursor): string {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

            return base64_encode((string) json_encode(['position' => [$position]] + $decoded));
        };
        foreach (['?', 'abc', $forged('{'), $forged('{"v": [1]}'), $forged('{"v": 1}'), $forged('{"v": [{"$regularExpression": {"pattern": ".", "options": ""}}, 1]}')] as $wrong) {
            try {
                $query->page(5, $wrong);
                self::fail("$wrong was accepted");
            } catch (InvalidCursorException) {
            }
        }
        self::assertSame([], $query->page(5, $forged('{"v": [{"$gt": -100}, 1]}'))->items, 'an operator is a value');

        $this->expectException(InvalidCursorException::class);
        self::orders()->orderBy(static fn (Order $o) => $o->id)->page(5, $cursor);
    }

    public function testAPageHasItsOwnLimit(): void
    {
        $this->expectException(LogicException::class);
        self::orders()->take(3)->page(5);
    }

    public function testCountsTheResultsOfAllThePages(): void
    {
        $results = new Results(self::orders()->where(static fn (Order $o) => $o->paid)->orderBy(static fn (Order $o) => $o->id), 10, 5);
        $paid = array_values(array_filter(self::$orders, static fn (Order $o) => $o->paid));

        self::assertCount(\count($paid), $results);
        self::assertSame(array_column(\array_slice($paid, 10, 5), 'id'), array_column(iterator_to_array($results), 'id'));
    }

    public function testStartsFromAPipeline(): void
    {
        $since = new \DateTimeImmutable('2026-02-01');
        $query = self::$store->fromPipeline(Order::class, [
            ['$match' => ['created' => ['$gte' => $since], 'status' => Fixtures\Status::Open]],
            ['$sort' => ['_id' => 1]],
            ['$limit' => 50],
        ])->where(static fn (Order $o) => $o->paid)->orderByDescending(static fn (Order $o) => $o->id);
        $expected = \array_slice(array_values(array_filter(self::$orders, static fn (Order $o) => $o->createdAt >= $since && Fixtures\Status::Open === $o->status)), 0, 50);
        $expected = array_column(array_reverse(array_filter($expected, static fn (Order $o) => $o->paid)), 'id');

        self::assertSame($expected, array_column($query->toList(), 'id'));
        self::assertSame(\count($expected), $query->count());
        self::assertSame(\array_slice($expected, 0, 4), array_column($query->page(4)->items, 'id'));

        $graph = self::$store->fromPipeline(Order::class, [['$match' => ['_id' => 1]], ['$graphLookup' => ['from' => 'orders', 'startWith' => ['$add' => ['$_id', 1]], 'connectFromField' => '_id', 'connectToField' => '_id', 'as' => 'found']], ['$unwind' => '$found'], ['$replaceWith' => '$found']]);
        self::assertSame([2], array_column($graph->toList(), 'id'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delete() cannot follow fromPipeline()');
        $query->delete();
    }
}
