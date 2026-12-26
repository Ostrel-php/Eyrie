<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Country;
use App\Order;
use App\User;
use Eyrie\Database;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\MappingException;
use Eyrie\Results;
use Eyrie\Tests\Fixtures\OrderRepository;

/** The finders of a repository that no longer extends the one of Doctrine, and the results that replace its paginator. */
final class FindersIntegrationTest extends TestCase
{
    private Database $database;
    private OrderRepository $orders;

    protected function setUp(): void
    {
        $this->database = self::database();
        $this->orders = new OrderRepository($this->database);
    }

    public function testAnEntityIsFoundByItsKey(): void
    {
        $first = $this->orders->findAll()[0];

        self::assertEquals($first, $this->orders->find($first->id));
        self::assertEquals($first, $this->orders->find((string) $first->id));
        self::assertEquals($first, $this->orders->find(['id' => $first->id]));
        self::assertNull($this->orders->find(0));
    }

    public function testTheCriteriaAreValuesListsAndEntities(): void
    {
        $all = $this->database->from(Order::class)->include(static fn (Order $o) => $o->user)->orderBy(static fn (Order $o) => $o->id)->toList();
        $user = $all[0]->user;
        $ids = static fn (array $orders) => array_column($orders, 'id');
        $expected = $ids(array_filter($all, static fn (Order $o) => $o->user->id === $user->id));

        self::assertSame($expected, $ids($this->orders->findBy(['user' => $user], ['id' => 'ASC'])));
        self::assertSame($expected, $ids($this->orders->findBy(['user' => $user->id], ['id' => 'ASC'])));
        self::assertSame(\count($expected), $this->orders->count(['user' => $user]));
        self::assertSame([$all[1]->id, $all[0]->id], $ids($this->orders->findBy(['id' => [$all[0]->id, $all[1]->id]], ['id' => \SortDirection::Descending])));
        self::assertSame([], $this->orders->findBy(['id' => []]));
        self::assertSame([$all[2]->id], $ids($this->orders->findBy([], ['id' => 'asc'], 1, 2)));
        self::assertSame($all[\count($all) - 1]->id, $this->orders->findOneBy([], ['id' => 'DESC'])?->id);
    }

    public function testTheRelationsAreLoadedOnDemand(): void
    {
        $order = $this->orders->findOneBy([], ['id' => 'ASC'], [
            static fn (Order $o) => $o->user->country,
            [static fn (Order $o) => $o->user, static fn (User $u) => $u->orders],
        ]);

        self::assertNotNull($order);
        self::assertInstanceOf(Country::class, $order->user->country);
        self::assertNotEmpty($order->user->orders);
        self::assertFalse(new \ReflectionProperty(Order::class, 'user')->isInitialized($this->orders->find($order->id) ?? $order));
    }

    public function testAWrongCriterionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->orders->findBy(['amount' => 'abc']);
    }

    public function testAnUnknownPropertyIsRefused(): void
    {
        $this->expectException(MappingException::class);
        $this->orders->findBy(['unknown' => 1]);
    }

    public function testTheResultsOfAPageKnowTheirTotal(): void
    {
        $query = $this->database->from(Order::class)->orderBy(static fn (Order $o) => $o->id);
        $all = $query->toList();
        $page = new Results($query, 1, 2);

        self::assertCount(\count($all), $page);
        self::assertEquals(\array_slice($all, 1, 2), iterator_to_array($page));
        self::assertSame(iterator_to_array($page), iterator_to_array($page));
        self::assertEquals($all, iterator_to_array(new Results($query)));
    }
}
