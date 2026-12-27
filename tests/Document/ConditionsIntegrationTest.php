<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Customer;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Order;
use Eyrie\Tests\Document\Fixtures\Status;
use MongoDB\Driver\BulkWrite;
use PHPUnit\Framework\Attributes\DataProvider;

/** Each condition finds the documents that array_filter() keeps with the same closure. */
final class ConditionsIntegrationTest extends DocumentTestCase
{
    private static DocumentStore $store;
    /** @var list<Order> */
    private static array $orders;

    public static function setUpBeforeClass(): void
    {
        self::emptyDatabase();
        self::$store = self::mongo();
        mt_srand(3);
        self::$orders = array_map(self::order(...), range(1, 400));
        $bulk = new BulkWrite();
        foreach (self::$orders as $order) {
            // half of the null values are in the document, as another application may write them
            $document = array_filter(DocumentHydrator::row($order, DocumentMetadata::for(Order::class)->fields), static fn (mixed $value) => null !== $value || 0 === mt_rand(0, 1));
            $bulk->insert($document);
        }
        self::$store->connection->manager->executeBulkWrite('eyrie_tests.orders', $bulk);
    }

    private static function order(int $id): Order
    {
        $order = new Order();
        $order->id = $id;
        $order->number = 'N'.$id;
        $order->note = self::pick([null, '', 'ada', 'Ada', 'été', 'ÉTÉ', 'a.c', 'abc', "x\ny", '$number', '100%', 'a_c', "l'eau", 'z#z', 'a\\b', ' d ']);
        $order->total = mt_rand(-5, 20);
        $order->discount = self::pick([null, 0, 1, 5, 10]);
        $order->paid = (bool) mt_rand(0, 1);
        $order->status = self::pick(Status::cases());
        $order->createdAt = new \DateTimeImmutable('2026-01-01')->modify('+'.mt_rand(0, 60 * 24 * 90).' minutes');
        $order->paidAt = self::pick([null, $order->createdAt->modify('+2 days'), $order->createdAt->modify('+40 days')]);
        $order->shipping = new Address(self::pick(['Paris', 'Rome']), self::pick([null, '75001', '00100', 'ada']));
        $order->billing = self::pick([null, new Address('Paris'), new Address('Rome', '00100')]);
        for ($i = mt_rand(0, 4); 0 < $i; --$i) {
            $order->lines[] = new Line(self::pick(['A', 'B', 'C', '$total', 'É']), mt_rand(1, 6), mt_rand(1, 6), mt_rand(1, 9) / 2, self::pick([null, 'fragile', '']), self::pick([[], [1], [1, 2], [5, 9]]));
        }
        $order->tags = self::pick([[], ['php'], ['go', 'php'], ['sql'], ['$x', 'PHP']]);
        $order->customer = self::pick([null, new Customer(1), new Customer(2)]);

        return $order;
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $values
     *
     * @return T
     */
    private static function pick(array $values): mixed
    {
        return $values[mt_rand(0, \count($values) - 1)];
    }

    /** @param \Closure(Order): bool $condition */
    #[DataProvider('conditions')]
    public function testFindsWhatPhpKeeps(\Closure $condition): void
    {
        $expected = array_values(array_map(static fn (Order $o) => $o->id, array_filter(self::$orders, $condition)));
        $query = self::$store->from(Order::class)->where($condition)->orderBy(static fn (Order $o) => $o->id);

        self::assertSame($expected, array_map(static fn (Order $o) => $o->id, $query->toList()), (string) json_encode($query->toCommand(), \JSON_PARTIAL_OUTPUT_ON_ERROR));
        self::assertSame(\count($expected), $query->count());
        self::assertSame([] !== $expected, $query->any());
    }

    /** @return iterable<string, array{\Closure(Order): bool}> */
    public static function conditions(): iterable
    {
        /** @var string|null $null */
        $null = null;
        /** @var list<string> $nothing */
        $nothing = [];
        $n = 5;
        $ada = 'ada';
        $at = new \DateTimeImmutable('2026-02-08');
        $dollar = '$number';
        $skus = ['A', 'B'];
        $mixed = ['ada', null];
        $words = ['a', 'é'];
        /** @var bool $flag */
        $flag = false;
        $address = new Address('Rome', '00100');
        $customer = new Customer(2);
        $zone = new \DateTimeZone('Asia/Tokyo');
        $month = '+1 month';

        yield 'equal' => [static fn (Order $o) => $o->note === $ada];
        yield 'equal to a null value' => [static fn (Order $o) => $o->note === $null];
        yield 'not equal' => [static fn (Order $o) => 'ada' !== $o->note];
        yield 'not null' => [static fn (Order $o) => null !== $o->note];
        yield 'negated equality' => [static fn (Order $o) => !($o->note === $ada)];
        yield 'range' => [static fn (Order $o) => $o->total > $n && $o->total <= 12];
        yield 'value first' => [static fn (Order $o) => 5 < $o->total];
        yield 'boolean' => [static fn (Order $o) => $o->paid];
        yield 'negated boolean' => [static fn (Order $o) => !$o->paid || 3 === $o->total];
        yield 'enum' => [static fn (Order $o) => Status::Paid === $o->status];
        yield 'date' => [static fn (Order $o) => $o->createdAt >= $at];
        yield 'embedded' => [static fn (Order $o) => 'Paris' === $o->shipping->city && null === $o->shipping->zip];
        yield 'embedded, not equal' => [static fn (Order $o) => '75001' !== $o->shipping->zip];
        yield 'embedded that can be null' => [static fn (Order $o) => 'Rome' === $o->billing?->city];
        yield 'embedded that can be null, not equal' => [static fn (Order $o) => 'Rome' !== $o->billing?->city];
        yield 'embedded without value' => [static fn (Order $o) => null === $o->billing];
        yield 'whole embedded object' => [static fn (Order $o) => $o->billing == $address];
        yield 'key of a reference' => [static fn (Order $o) => 2 === $o->customer?->id];
        yield 'reference' => [static fn (Order $o) => $o->customer == $customer];
        yield 'without reference' => [static fn (Order $o) => null === $o->customer];
        yield 'in' => [static fn (Order $o) => \in_array($o->note, ['ada', 'été'], true)];
        yield 'in with null' => [static fn (Order $o) => \in_array($o->note, $mixed, true)];
        yield 'not in with null' => [static fn (Order $o) => !\in_array($o->note, $mixed, true)];
        yield 'in nothing' => [static fn (Order $o) => \in_array($o->note, $nothing, true)];
        yield 'in enums' => [static fn (Order $o) => \in_array($o->status, [Status::Open], true)];
        yield 'list contains' => [static fn (Order $o) => \in_array('php', $o->tags, true)];
        yield 'list does not contain' => [static fn (Order $o) => !\in_array('php', $o->tags, true)];
        yield 'list contains a dollar' => [static fn (Order $o) => \in_array('$x', $o->tags, true)];
        yield 'list contains a field' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => \in_array($l->quantity, $l->marks, true))];
        yield 'list equals' => [static fn (Order $o) => ['go', 'php'] === $o->tags];
        yield 'empty list' => [static fn (Order $o) => [] === $o->tags];
        yield 'starts with' => [static fn (Order $o) => str_starts_with($o->note ?? '', 'a')];
        yield 'starts with, by an index' => [static fn (Order $o) => str_starts_with($o->number, 'N1')];
        yield 'contains a dot' => [static fn (Order $o) => null !== $o->note && str_contains($o->note, 'a.c')];
        yield 'contains special characters' => [static fn (Order $o) => null !== $o->note && (str_contains($o->note, '%') || str_contains($o->note, '#') || str_contains($o->note, '\\') || str_contains($o->note, "'"))];
        yield 'ends after a line break' => [static fn (Order $o) => null !== $o->note && str_ends_with($o->note, 'y')];
        yield 'ends before a line break' => [static fn (Order $o) => null !== $o->note && str_ends_with($o->note, 'x')];
        yield 'ends with, computed' => [static fn (Order $o) => str_ends_with($o->note ?? 'ada', 'a')];
        yield 'text of a field' => [static fn (Order $o) => str_contains($o->number, (string) $n) && str_ends_with($o->number, $o->shipping->zip ?? '5')];
        yield 'dollar' => [static fn (Order $o) => $o->note === $dollar];
        yield 'dollar in an expression' => [static fn (Order $o) => $o->note.'' === $dollar && null !== $o->note];
        yield 'any' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => 'A' === $l->sku && $l->quantity > 3)];
        yield 'any with values' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => \in_array($l->sku, $skus, true) && $l->comment === $null)];
        yield 'any with a negation' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => !($l->quantity > 3) || 'fragile' !== $l->comment)];
        yield 'not any' => [static fn (Order $o) => !array_any($o->lines, static fn (Line $l) => $l->quantity > 4)];
        yield 'all' => [static fn (Order $o) => array_all($o->lines, static fn (Line $l) => $l->quantity > 2)];
        yield 'any, two fields' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => $l->quantity > $l->minimum && 'A' === $l->sku)];
        yield 'any, field of the document' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => $l->quantity === $o->total)];
        yield 'any, nested' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => array_any($l->marks, static fn (int $m) => $m > 4))];
        yield 'any, nested, two conditions' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => array_any($l->marks, static fn (int $m) => $m > 4 && $m < 8))];
        yield 'any, nested, two exclusions' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => array_any($l->marks, static fn (int $m) => 1 !== $m && 5 !== $m))];
        yield 'all, nested, outer fields' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => array_all($l->marks, static fn (int $m) => $m < $l->quantity && $m !== $o->total))];
        yield 'any on texts' => [static fn (Order $o) => array_any($o->tags, static fn (string $t) => str_starts_with($t, 'p'))];
        yield 'any on texts, or' => [static fn (Order $o) => array_any($o->tags, static fn (string $t) => 'go' === $t || 'sql' === $t)];
        yield 'any on texts, negated' => [static fn (Order $o) => array_any($o->tags, static fn (string $t) => !str_starts_with($t, 'p'))];
        yield 'all on texts' => [static fn (Order $o) => array_all($o->tags, static fn (string $t) => 'php' === $t)];
        yield 'all on texts, negated' => [static fn (Order $o) => array_all($o->tags, static fn (string $t) => 'php' !== $t)];
        yield 'any on texts, after a null' => [static fn (Order $o) => array_any($o->lines, static fn (Line $l) => $l->comment === $null)];
        yield 'any value of PHP' => [static fn (Order $o) => array_any($words, static fn (string $w) => str_contains($o->note ?? '', $w))];
        yield 'any value of PHP, in the query language' => [static fn (Order $o) => array_any($skus, static fn (string $s) => $o->shipping->zip === $s || $o->number === 'N'.$n)];
        yield 'all values of PHP' => [static fn (Order $o) => array_all($words, static fn (string $w) => !str_contains($o->number, $w))];
        yield 'number of elements' => [static fn (Order $o) => \count($o->lines) > 2];
        yield 'no element' => [static fn (Order $o) => 0 === \count($o->tags)];
        yield 'number of chosen elements' => [static fn (Order $o) => 2 === \count(array_filter($o->lines, static fn (Line $l) => $l->quantity > 3))];
        yield 'any of the chosen elements' => [static fn (Order $o) => array_any(array_filter($o->lines, static fn (Line $l) => $l->quantity > 3), static fn (Line $l) => 'A' === $l->sku)];
        yield 'sum of the elements' => [static fn (Order $o) => array_sum(array_map(static fn (Line $l) => $l->price * $l->quantity, $o->lines)) > 20];
        yield 'sum of a property' => [static fn (Order $o) => array_sum(array_column($o->lines, 'quantity')) === $o->total];
        yield 'sum of the chosen elements' => [static fn (Order $o) => array_sum(array_map(static fn (Line $l) => $l->quantity, array_filter($o->lines, static fn (Line $l) => $l->sku !== $ada && $l->quantity < $o->total))) > 5];
        yield 'nested sum' => [static fn (Order $o) => array_sum(array_map(static fn (Line $l) => array_sum($l->marks), $o->lines)) > 14];
        yield 'two fields' => [static fn (Order $o) => null !== $o->discount && $o->total > $o->discount];
        yield 'two fields that can be null' => [static fn (Order $o) => $o->note === $o->shipping->zip];
        yield 'computed' => [static fn (Order $o) => $o->total * 2 - 1 > 10];
        yield 'computed, null as 0' => [static fn (Order $o) => $o->total - ($o->discount ?? 0) > 4];
        yield 'negative modulo' => [static fn (Order $o) => -1 === $o->total % 3];
        yield 'division' => [static fn (Order $o) => 3.5 === $o->total / 2];
        yield 'choice' => [static fn (Order $o) => ($o->paid ? $o->total : 0) > 5];
        yield 'decided in PHP' => [static fn (Order $o) => null === $null || str_contains($o->number, $null)];
        yield 'decided in PHP, false' => [static fn (Order $o) => $flag && $o->total > 0];
        yield 'constant' => [static fn (Order $o) => $o->total > 0 || $flag];
        yield 'lower case' => [static fn (Order $o) => 'ada' === strtolower($o->note ?? '')];
        yield 'lower case with accents' => [static fn (Order $o) => null !== $o->note && 'été' === mb_strtolower($o->note)];
        yield 'lower case, not equal' => [static fn (Order $o) => null === $o->note || 'été' !== mb_strtolower($o->note)];
        yield 'lower case compared with a capital' => [static fn (Order $o) => null !== $o->note && 'Été' === mb_strtolower($o->note)];
        yield 'search in lower case' => [static fn (Order $o) => null !== $o->note && str_contains(mb_strtolower($o->note), 'té')];
        yield 'upper case' => [static fn (Order $o) => 'ADA' === strtoupper($o->note ?? '')];
        yield 'length' => [static fn (Order $o) => 3 === mb_strlen($o->note ?? '')];
        yield 'bytes' => [static fn (Order $o) => 5 === \strlen($o->note ?? '')];
        yield 'trim' => [static fn (Order $o) => 'd' === trim($o->note ?? '')];
        yield 'trim characters' => [static fn (Order $o) => 'd' === trim($o->note ?? '', 'a')];
        yield 'substring' => [static fn (Order $o) => 'da' === mb_substr($o->note ?? '', 1)];
        yield 'end of a text' => [static fn (Order $o) => 'té' === mb_substr($o->note ?? '', -2)];
        yield 'middle of a text' => [static fn (Order $o) => '1' === mb_substr($o->number, 1, -1)];
        yield 'position' => [static fn (Order $o) => 1 === mb_strpos($o->number, '1')];
        yield 'position not found' => [static fn (Order $o) => false === mb_strpos($o->number, '1')];
        yield 'absolute value' => [static fn (Order $o) => 3 === abs($o->total)];
        yield 'month' => [static fn (Order $o) => '2026-01' === $o->createdAt->format('Y-m')];
        yield 'day in a time zone' => [static fn (Order $o) => '2026-02-01 %' === $o->createdAt->setTimezone($zone)->format('Y-m-d %')];
        yield 'one month later' => [static fn (Order $o) => $o->createdAt->modify($month) > $at];
        yield 'one month later, as a text' => [static fn (Order $o) => '2026-03-03' === $o->createdAt->modify('+1 month')->format('Y-m-d')];
        yield 'moved by days and hours' => [static fn (Order $o) => $o->createdAt->modify('-2 days 6 hours') < $at];
        yield 'days between' => [static fn (Order $o) => null !== $o->paidAt && 40 === $o->createdAt->diff($o->paidAt)->days];
    }

    public function testAValueIsNeverReadAsAnOperator(): void
    {
        /** @var mixed $received from a form */
        $received = ['$ne' => ''];
        $query = self::$store->from(Order::class);

        self::assertSame(0, $query->where(static fn (Order $o) => $o->note === $received)->count());
        self::assertSame(0, $query->where(static fn (Order $o) => \in_array($o->note, [$received], true))->count());
        self::assertSame(0, $query->wherePath('note', '=', $received)->count());
        self::assertSame(0, $query->where(static fn (Order $o) => $o->note.'' === $received)->count());
    }

    public function testNullIsNeitherBeforeNorAfterAValue(): void
    {
        $query = self::$store->from(Order::class);
        $null = null;
        $with = \count(array_filter(self::$orders, static fn (Order $o) => null !== $o->discount));

        self::assertSame($with, $query->where(static fn (Order $o) => $o->discount < 100)->count());
        self::assertSame($with, $query->where(static fn (Order $o) => $o->discount + 0 < 100)->count());
        self::assertSame(0, $query->where(static fn (Order $o) => $o->total > $null)->count());
    }

    public function testWherePathAndOrderByPath(): void
    {
        $query = self::$store->from(Order::class)->wherePath('shipping.city', '=', 'Rome')->wherePath('note', 'contains', 'T', ignoreCase: true)->orderByPath('total', \SortDirection::Descending)->orderByPath('id');
        $expected = array_values(array_filter(self::$orders, static fn (Order $o) => 'Rome' === $o->shipping->city && str_contains(mb_strtolower($o->note ?? ''), 't')));
        usort($expected, static fn (Order $a, Order $b) => [$b->total, $a->id] <=> [$a->total, $b->id]);

        self::assertNotSame([], $expected);
        self::assertSame(array_column($expected, 'id'), array_column($query->toList(), 'id'));
        self::assertSame(\count($expected), $query->wherePath('status', 'in', Status::cases())->count());
    }

    public function testOrderAndLimits(): void
    {
        $query = self::$store->from(Order::class)->orderByDescending(static fn (Order $o) => $o->total * 2)->orderBy(static fn (Order $o) => $o->id);
        $expected = self::$orders;
        usort($expected, static fn (Order $a, Order $b) => [$b->total, $a->id] <=> [$a->total, $b->id]);
        $ids = array_column($expected, 'id');

        self::assertSame(\array_slice($ids, 10, 5), array_column($query->skip(10)->take(5)->toList(), 'id'));
        self::assertSame($ids[0], $query->first()?->id);
        self::assertSame(5, $query->skip(10)->take(5)->count());
        self::assertSame([], $query->take(0)->toList());
        self::assertSame($ids, array_map(static fn (Order $o) => $o->id, iterator_to_array($query)));
    }

    public function testTheDocumentsWithoutValueComeFirst(): void
    {
        $query = self::$store->from(Order::class);

        self::assertNull($query->orderBy(static fn (Order $o) => $o->discount)->first()?->discount);
        self::assertSame(10, $query->orderByDescending(static fn (Order $o) => $o->discount)->first()?->discount);
    }

    public function testAggregates(): void
    {
        $query = self::$store->from(Order::class);
        $discounts = array_filter(array_column(self::$orders, 'discount'), static fn (?int $discount) => null !== $discount);
        $none = $query->where(static fn (Order $o) => $o->total > 1000);

        self::assertSame(array_sum($discounts), $query->sum(static fn (Order $o) => $o->discount));
        self::assertEqualsWithDelta(array_sum($discounts) / \count($discounts), $query->average(static fn (Order $o) => $o->discount), 1e-9);
        \assert([] !== $discounts);
        self::assertSame(min($discounts), $query->min(static fn (Order $o) => $o->discount));
        self::assertEquals(max([new \DateTimeImmutable('@0'), ...array_column(self::$orders, 'createdAt')]), $query->max(static fn (Order $o) => $o->createdAt));
        self::assertSame(array_sum(array_map(static fn (Order $o) => $o->total * 2, self::$orders)), $query->sum(static fn (Order $o) => $o->total * 2));
        self::assertSame(0, $none->sum(static fn (Order $o) => $o->total));
        self::assertNull($none->average(static fn (Order $o) => $o->total));
        self::assertNull($none->max(static fn (Order $o) => $o->number));
    }

    public function testReadsTheObjects(): void
    {
        foreach (self::$store->from(Order::class)->orderBy(static fn (Order $o) => $o->id)->toList() as $i => $order) {
            $expected = clone self::$orders[$i];
            unset($expected->customer); // a reference is not loaded
            self::assertEquals($expected, $order);
            self::assertFalse(new \ReflectionProperty($order, 'customer')->isInitialized($order));
        }
    }
}
