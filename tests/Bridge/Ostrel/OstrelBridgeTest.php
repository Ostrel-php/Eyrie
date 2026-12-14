<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Ostrel;

use App\User;
use Eyrie\Bridge\Ostrel\QueryFilter;
use Eyrie\Bridge\Ostrel\QueryPaginator;
use Eyrie\Database;
use Eyrie\Tests\TestCase;
use Ostrel\Bridge\Doctrine\FilterBy;
use Ostrel\Bridge\Doctrine\FilterOperator;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;
use Symfony\Component\ObjectMapper\ObjectMapper;

/** The Ostrel bridge against PostgreSQL. */
final class OstrelBridgeTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
    }

    public function testPaginateSortsCountsAndPages(): void
    {
        $page = new QueryPaginator()->paginate($this->database->from(User::class), new Pagination(page: 2, itemsPerPage: 2), Sort::fromString('-age', ['age']));

        self::assertSame(['Ada', 'Ken'], array_column($page->items, 'firstName'), 'ages 85, 41, then 36, 25 on page 2');
        self::assertSame(5, $page->totalItems);
        self::assertSame(3, $page->totalPages());
        self::assertTrue($page->hasNext());
    }

    public function testPaginateBreaksTiesWithThePrimaryKeyAndSortsThroughRelations(): void
    {
        $page = new QueryPaginator()->paginate(
            $this->database->from(User::class),
            new Pagination(itemsPerPage: 10),
            Sort::fromString('country', ['country']),
            sortFields: ['country' => 'country.code'],
            count: false,
        );

        self::assertSame([4, 1, 2, 3, 5], array_column($page->items, 'id'), 'FI, GB, GB (by id), US, then no country (PostgreSQL sorts NULL last)');
        self::assertNull($page->totalItems);
    }

    public function testPaginateMapsTheItems(): void
    {
        $page = new QueryPaginator(new ObjectMapper())->paginate(
            $this->database->from(User::class)->where(static fn (User $u) => $u->age > 40),
            new Pagination(),
            map: UserItem::class,
        );

        self::assertEquals([new UserItem(2, 'alan@example.com'), new UserItem(3, 'grace@example.com')], $page->items);
    }

    public function testFilterAppliesTheFilterDto(): void
    {
        $filter = new UserFilter();
        $filter->email = 'A';
        $filter->minAge = 18;
        $filter->status = ['active', 'pending'];
        $filter->country = 'GB';

        $users = new QueryFilter()->apply($this->database->from(User::class), $filter)->orderBy(static fn (User $u) => $u->id)->toList();

        self::assertSame(['Ada', 'Alan'], array_column($users, 'firstName'), 'email starting with "a" whatever the case, adult, active or pending, in GB');
        self::assertCount(5, new QueryFilter()->apply($this->database->from(User::class), new UserFilter())->toList(), 'an empty filter keeps every row');
    }
}

final class UserItem
{
    public function __construct(public int $id = 0, public string $email = '')
    {
    }
}

final class UserFilter
{
    #[FilterBy(FilterOperator::StartsWith)]
    public ?string $email = null;

    #[FilterBy(FilterOperator::GreaterThanOrEqual, field: 'age')]
    public ?int $minAge = null;

    /** @var list<string>|null */
    public ?array $status = null;

    #[FilterBy(field: 'country.code')]
    public ?string $country = null;
}
