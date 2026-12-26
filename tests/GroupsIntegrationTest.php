<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Order;
use Eyrie\Database;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Groups;
use Eyrie\Tests\Fixtures\OrderSummary;
use PHPUnit\Framework\Attributes\DataProvider;

/** The closures after groupBy() receive the results: filtering and ordering them in SQL or in PHP is the same. */
final class GroupsIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
    }

    /** @return Groups<OrderSummary> */
    private function summaries(): Groups
    {
        $source = 'test';

        return $this->database->from(Order::class)->groupBy(
            static fn (Order $o) => $o->user->firstName,
            static fn (string $user, array $orders) => new OrderSummary($user, \count($orders), array_sum(array_column($orders, 'amount')), last: max(array_map(static fn (Order $o) => $o->placedAt, $orders)), source: $source),
        );
    }

    /** @return iterable<string, array{\Closure(OrderSummary): bool}> */
    public static function predicates(): iterable
    {
        $min = 60;
        $names = ['Ada', 'Linus'];
        yield 'aggregate' => [static fn (OrderSummary $s) => $s->total > $min];
        yield 'key' => [static fn (OrderSummary $s) => \in_array($s->user, $names, true)];
        yield 'or' => [static fn (OrderSummary $s) => $s->orders > 2 || $s->total >= 300];
        yield 'not' => [static fn (OrderSummary $s) => !($s->total > 100)];
        yield 'computed' => [static fn (OrderSummary $s) => $s->total / $s->orders > 99.5];
        yield 'date' => [static fn (OrderSummary $s) => '04' === $s->last?->format('m')];
        yield 'none' => [static fn (OrderSummary $s) => $s->total < 0];
    }

    /** @param \Closure(OrderSummary): bool $predicate */
    #[DataProvider('predicates')]
    public function testWhereFiltersTheResults(\Closure $predicate): void
    {
        $expected = array_values(array_filter($this->summaries()->toList(), $predicate));

        self::assertEquals($expected, $this->summaries()->where($predicate)->toList());
        self::assertSame(\count($expected), $this->summaries()->where($predicate)->count());
    }

    public function testOrderAndPaging(): void
    {
        $expected = $this->summaries()->toList();
        usort($expected, static fn (OrderSummary $a, OrderSummary $b) => $b->total <=> $a->total);
        $byTotal = $this->summaries()->orderByDescending(static fn (OrderSummary $s) => $s->total);

        self::assertSame(['Alan', 'Ada', 'Linus'], array_column($byTotal->toList(), 'user'));
        self::assertEquals($expected, $byTotal->toList());
        self::assertEquals(\array_slice($expected, 1, 1), $byTotal->skip(1)->take(1)->toList());
        self::assertEquals($expected[0], $byTotal->first());
        self::assertSame(2, $byTotal->take(2)->count());
        self::assertSame(['Ada', 'Alan'], array_column($this->summaries()->take(2)->toList(), 'user'), 'ordered by key without orderBy()');
    }

    public function testEqualResultsStayOrderedByKey(): void
    {
        $rows = $this->database->from(Order::class)->groupBy(static fn (Order $o) => $o->id, static fn (int $id, array $orders) => [$id, 'count' => \count($orders)])
            ->orderByDescending(static fn (array $row) => $row['count'])
            ->where(static fn (array $row) => $row[0] > 1)
            ->toList();

        self::assertSame([2, 3, 4, 5, 6], array_column($rows, 0));
    }

    public function testASingleValueIsTheParameterItself(): void
    {
        $max = 250;
        $totals = $this->database->from(Order::class)->groupBy(static fn (Order $o) => $o->user->id, static fn (int $user, array $orders) => array_sum(array_column($orders, 'amount')))
            ->where(static fn (int $total) => $total < $max)
            ->orderByDescending(static fn (int $total) => $total)
            ->toList();

        self::assertSame([200, 60], $totals);
    }

    public function testEachAggregateAndParameterIsWrittenOnce(): void
    {
        $start = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $rate = 2;
        $min = 10;
        [$sql, $params] = $this->database->from(Order::class)
            ->where(static fn (Order $o) => $o->placedAt >= $start)
            ->groupBy(static fn (Order $o) => $o->user->id, static fn (int $user, array $orders) => ['user' => $user, 'total' => array_sum(array_map(static fn (Order $o) => $o->amount * $rate, $orders))])
            ->where(static fn (array $row) => $row['total'] > $min)
            ->orderByDescending(static fn (array $row) => $row['total'])
            ->take(10)
            ->toSql();

        !self::isPostgres() || self::assertSame('SELECT * FROM (SELECT t0."user_id", SUM((t0."amount" * ?)) FROM "orders" t0 WHERE (t0."placed_at" >= ?) GROUP BY 1) AS g (c0, c1) WHERE (g.c1 > ?) ORDER BY g.c1 DESC, g.c0 ASC LIMIT 10', $sql);
        self::assertSame([2, '2026-01-01 00:00:00.000000'.(self::isMysql() ? '' : '+00:00'), 10], $params);
    }

    public function testAKeyOfSeveralValues(): void
    {
        $orders = $this->database->from(Order::class);
        $key = static fn (Order $o) => ['user' => $o->user->firstName, 'country' => $o->user->country?->code, 'month' => $o->placedAt->format('Y-m')];
        $result = static fn (array $key, array $orders) => ['month' => $key['month'], 'total' => array_sum(array_column($orders, 'amount')), 'user' => $key['user'], 'country' => $key['country'], 'orders' => \count($orders)];
        $groups = [];
        foreach ($orders->include(static fn (Order $o) => $o->user->country)->toList() as $order) {
            $groups[serialize($key($order))][] = $order;
        }
        $expected = array_values(array_map(static fn (array $rows) => $result($key($rows[0]), $rows), $groups));
        $byKey = static fn (array $a, array $b) => [$a['user'], $a['country'] ?? '~', $a['month']] <=> [$b['user'], $b['country'] ?? '~', $b['month']];
        usort($expected, $byKey);
        $query = $orders->groupBy($key, $result);

        self::assertGreaterThan(3, \count($expected));
        self::assertEquals($expected, $query->toList(), 'ordered by the values of the key, in turn');
        self::assertSame(\count($expected), $query->count());

        $month = '2026-02';
        self::assertEquals(
            array_values(array_filter($expected, static fn (array $row) => $row['month'] >= $month && null !== $row['country'])),
            $query->where(static fn (array $row) => $row['month'] >= $month && null !== $row['country'])->toList(),
        );
        usort($expected, static fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: $byKey($a, $b));
        self::assertEquals($expected, $query->orderByDescending(static fn (array $row) => $row['total'])->toList());
    }

    public function testAKeyOfSeveralValuesByPosition(): void
    {
        $summaries = $this->database->from(Order::class)
            ->groupBy(static fn (Order $o) => [$o->user->firstName, $o->amount], static fn (array $key, array $orders) => new OrderSummary($key[0], \count($orders), $key[1]))
            ->where(static fn (OrderSummary $s) => 'Ada' === $s->user);
        $amounts = array_unique(array_column($this->database->from(Order::class)->where(static fn (Order $o) => 'Ada' === $o->user->firstName)->toList(), 'amount'));
        sort($amounts);

        self::assertSame($amounts, array_column($summaries->toList(), 'total'));
    }

    /** @return iterable<string, array{\Closure, \Closure, string}> */
    public static function wrongKeys(): iterable
    {
        $local = 1;
        yield 'whole array' => [static fn (Order $o) => ['id' => $o->id], static fn (array $key, array $orders) => [$key], "return its values, such as \$key['id']"];
        yield 'unknown value' => [static fn (Order $o) => [$o->id, $o->amount], static fn (array $key, array $orders) => $key[2], 'The key of the group has no value 2'];
        yield 'single value' => [static fn (Order $o) => $o->id, static fn (array $key, array $orders) => $key['id'], 'is a single value, and not an array'];
        yield 'variable name' => [static fn (Order $o) => [$o->id], static fn (array $key, array $orders) => $key[$local], 'are read by a literal'];
        yield 'empty' => [static fn (Order $o) => [], static fn (array $key, array $orders) => \count($orders), 'is a value, or an array of values'];
        yield 'object' => [static fn (Order $o) => new OrderSummary('', $o->amount, 0), static fn (OrderSummary $key, array $orders) => \count($orders), 'is a value, or an array of values'];
        yield 'value of PHP' => [static fn (Order $o) => [$o->id, $local], static fn (array $key, array $orders) => $key[0], 'must be read from the entity'];
    }

    /**
     * @template S
     *
     * @param \Closure(Order): mixed                    $key
     * @param \Closure(mixed, non-empty-list<Order>): S $result
     */
    #[DataProvider('wrongKeys')]
    public function testAWrongKeyIsRefused(\Closure $key, \Closure $result, string $message): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage($message);
        $this->database->from(Order::class)->groupBy($key, $result)->toSql();
    }

    /** @return iterable<string, array{\Closure(OrderSummary): mixed, string}> */
    public static function unknownValues(): iterable
    {
        yield 'computed by the constructor' => [static fn (OrderSummary $s) => 'x' === $s->label, 'label is not computed by the database'];
        yield 'given by PHP' => [static fn (OrderSummary $s) => 'x' === $s->source, 'source is not computed by the database'];
    }

    /** @param \Closure(OrderSummary): mixed $predicate */
    #[DataProvider('unknownValues')]
    public function testAValueUnknownToTheDatabaseIsRefused(\Closure $predicate, string $message): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage($message);
        $this->summaries()->where($predicate)->toSql();
    }

    public function testTheOrderOfTheRowsIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('orderBy(), take() and skip() go after groupBy()');
        $this->database->from(Order::class)->take(3)->groupBy(static fn (Order $o) => $o->id, static fn (int $id, array $orders) => $id);
    }
}
