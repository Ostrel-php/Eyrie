<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentQuery;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Order;
use MongoDB\BSON\Regex;
use PHPUnit\Framework\Attributes\DataProvider;

/** What is sent to MongoDB: the query language when it can say the condition, as it uses the indexes. */
final class MongoTranslationTest extends DocumentTestCase
{
    /** @return DocumentQuery<Order, Order> */
    private static function orders(): DocumentQuery
    {
        return self::store()->from(Order::class);
    }

    /** @param array<string, mixed> $match */
    private static function assertMatch(array $match, \Closure $condition): void
    {
        self::assertEquals(['aggregate' => 'orders', 'pipeline' => [['$match' => $match]]], self::orders()->where($condition)->toCommand());
    }

    public function testTheQueryLanguageIsUsedWhenItCan(): void
    {
        $sku = 'S7';
        self::assertMatch(['$and' => [['total' => ['$gt' => 500]], ['total' => ['$lt' => 600]]]], static fn (Order $o) => $o->total > 500 && $o->total < 600);
        self::assertMatch(['number' => ['$regex' => new Regex('^u2\.9', 's')]], static fn (Order $o) => str_starts_with($o->number, 'u2.9'));
        self::assertMatch(['tags' => ['$elemMatch' => ['$eq' => 't7']]], static fn (Order $o) => \in_array('t7', $o->tags, true));
        self::assertMatch(['lines' => ['$elemMatch' => ['$and' => [['sku' => ['$eq' => 'S7']], ['quantity' => ['$gt' => 50]]]]]], static fn (Order $o) => array_any($o->lines, static fn (Line $l) => $l->sku === $sku && $l->quantity > 50));
        self::assertMatch(['customer' => ['$eq' => 5]], static fn (Order $o) => 5 === $o->customer?->id);
    }

    public function testAnIndexStillFindsTheDocumentsThatAnExpressionChecks(): void
    {
        $command = self::orders()->where(static fn (Order $o) => array_any($o->lines, static fn (Line $l) => 'S7' === $l->sku && $l->quantity > $l->minimum))->toCommand();

        $match = $command['pipeline'][0]['$match'] ?? null;
        self::assertIsArray($match);
        self::assertIsArray($match['$and'] ?? null);
        self::assertSame(['lines' => ['$elemMatch' => ['sku' => ['$eq' => 'S7']]]], $match['$and'][0]);
        self::assertIsArray($match['$and'][1]);
        self::assertSame(['$expr'], array_keys($match['$and'][1]));
    }

    public function testAConditionDecidedByItsValuesIsNotSent(): void
    {
        /** @var string|null $search */
        $search = null;
        /** @var bool $never */
        $never = false;

        self::assertSame([], self::orders()->where(static fn (Order $o) => null === $search || str_contains($o->number, $search))->toCommand()['pipeline']);
        self::assertSame([['$match' => ['_id' => ['$in' => []]]]], self::orders()->where(static fn (Order $o) => $never && 5 === $o->total)->toCommand()['pipeline']);
    }

    public function testOrderAndLimits(): void
    {
        self::assertSame(
            [['$sort' => ['created' => -1, '_id' => 1]], ['$skip' => 20], ['$limit' => 10]],
            self::orders()->orderByDescending(static fn (Order $o) => $o->createdAt)->orderBy(static fn (Order $o) => $o->id)->skip(20)->take(10)->toCommand()['pipeline'],
        );
        self::assertSame(
            [['$set' => ['__order0' => ['$multiply' => ['$total', ['$literal' => 2]]]]], ['$sort' => ['__order0' => 1]], ['$unset' => ['__order0']]],
            self::orders()->orderBy(static fn (Order $o) => $o->total * 2)->toCommand()['pipeline'],
        );
    }

    #[DataProvider('refused')]
    public function testRefusesACondition(\Closure $condition, string $message): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage($message);

        self::orders()->where($condition)->toCommand();
    }

    /** @return iterable<string, array{\Closure, string}> */
    public static function refused(): iterable
    {
        yield 'field of another document' => [static fn (Order $o) => 'FR' === $o->customer?->country, 'in_array($customer, $store->from(Customer::class)->where(fn(Customer $x) => $x->country ...)->toList(), true)'];
        yield 'free data' => [static fn (Order $o) => \in_array(5, $o->data, true), 'give the type of its elements with #[ListOf]'];
        yield 'not a list' => [static fn (Order $o) => 0 === \count($o->shipping), '"shipping" is not a list']; // @phpstan-ignore argument.type
        yield 'not a boolean' => [static fn (Order $o) => (bool) $o->total, 'cannot be translated'];
        yield 'text as a condition' => [static fn (Order $o) => $o->number && $o->paid, '"number" is not a boolean'];
        yield 'lower case computed' => [static fn (Order $o) => mb_strtolower($o->number) === $o->note, 'mb_strtolower() can only be compared with a value'];
        yield 'upper case' => [static fn (Order $o) => 'ÉTÉ' === mb_strtoupper($o->number), 'compare it in lower case'];
        yield 'text in a computation' => [static fn (Order $o) => $o->createdAt * 2 > 4, 'this value is stored as a DateTimeImmutable']; // @phpstan-ignore binaryOp.invalid
        yield 'order on a list' => [static fn (Order $o) => $o->tags > ['a'], 'only === and !== can compare it'];
        yield 'letter of a date' => [static fn (Order $o) => '1' === $o->createdAt->format('j'), 'The letter j'];
        yield 'unknown property' => [static fn (Order $o) => 5 === $o->nothing, '$nothing is not a property stored in the document']; // @phpstan-ignore property.notFound
    }

    public function testRefusesWhatCannotBeAggregatedNorSorted(): void
    {
        foreach ([
            [static fn () => self::orders()->sum(static fn (Order $o) => $o->number), 'the sum of a string'], // @phpstan-ignore argument.type
            [static fn () => self::orders()->max(static fn (Order $o) => $o->tags), 'the max of a list'],
            [static fn () => self::orders()->orderBy(static fn (Order $o) => $o->tags)->toCommand(), 'and not by a list'],
        ] as [$run, $message]) {
            try {
                $run();
                self::fail($message);
            } catch (UntranslatableExpression $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testRefusesACapturedValueThatNeverMatches(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An ObjectId is compared with the text "65a"');

        self::store()->from(NotAnOrder::class)->wherePath('id', '=', '65a')->toCommand();
    }
}
