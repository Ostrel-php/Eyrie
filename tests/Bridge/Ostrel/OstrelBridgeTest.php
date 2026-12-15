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
use Ostrel\Pagination\CursorPagination;
use Ostrel\Pagination\Exception\InvalidPaginationException;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return iterable<string, array{string|null, array<string, string>}> */
    public static function sorts(): iterable
    {
        yield 'primary key' => [null, []];
        yield 'same directions' => ['age', []];
        yield 'mixed directions' => ['-status,age', []];
        yield 'nulls last' => ['nickname', []];
        yield 'nulls first' => ['-nickname', []];
        yield 'nulls through a relation' => ['-country,nickname', ['country' => 'country.code']];
    }

    /** @param array<string, string> $sortFields */
    #[DataProvider('sorts')]
    public function testCursorsGoThroughEveryPageInBothDirections(?string $order, array $sortFields): void
    {
        $sort = null === $order ? null : Sort::fromString($order, ['age', 'status', 'nickname', 'country']);
        $query = $this->database->from(User::class)->where(static fn (User $u) => $u->id > 0);
        $paginator = new QueryPaginator();
        $expected = array_column($paginator->paginate($query, new Pagination(itemsPerPage: 10), $sort, sortFields: $sortFields)->items, 'id');

        $pages = [];
        $cursor = null;
        do {
            $page = $paginator->paginateByCursor($query, new CursorPagination($cursor, 2), $sort, sortFields: $sortFields);
            $pages[] = array_column($page->items, 'id');
        } while (null !== $cursor = $page->next);
        self::assertSame(array_chunk($expected, 2), $pages);

        $back = [];
        while (null !== $cursor = $page->previous) {
            $page = $paginator->paginateByCursor($query, new CursorPagination($cursor, 2), $sort, sortFields: $sortFields);
            self::assertNotNull($page->next);
            $back[] = array_column($page->items, 'id');
        }
        self::assertSame(array_reverse(\array_slice(array_chunk($expected, 2), 0, 2)), $back);
    }

    public function testAClosureAndAProjectionArePaginatedByCursor(): void
    {
        $query = $this->database->from(User::class)->orderByDescending(static fn (User $u) => strtolower($u->email))->select(static fn (User $u) => ['email' => $u->email]);
        $first = new QueryPaginator()->paginateByCursor($query, new CursorPagination(itemsPerPage: 3));
        $second = new QueryPaginator()->paginateByCursor($query, new CursorPagination($first->next, 3));

        self::assertSame($query->toList(), [...$first->items, ...$second->items]);
        self::assertNull($second->next);
    }

    public function testAnInvalidCursorIsRefused(): void
    {
        $paginator = new QueryPaginator();
        $users = $this->database->from(User::class);
        $cursor = (string) $paginator->paginateByCursor($users, new CursorPagination(itemsPerPage: 2), Sort::fromString('age', ['age']))->next;
        $tampered = rtrim(strtr(base64_encode((string) preg_replace('/\[\d+,/', '["x",', (string) base64_decode(strtr($cursor, '-_', '+/'), true))), '+/', '-_'), '=');
        self::assertNotSame($cursor, $tampered);

        $this->database->transaction(static function (Database $db) use ($paginator, $users, $cursor, $tampered): void {
            foreach ([[$cursor, '-age'], ['nonsense', 'age'], [$tampered, 'age']] as [$invalid, $sort]) {
                try {
                    $paginator->paginateByCursor($users, new CursorPagination($invalid, 2), Sort::fromString($sort, ['age']));
                    self::fail('The cursor is refused');
                } catch (InvalidPaginationException $e) {
                    self::assertSame('The cursor is invalid, or was built for another sort.', $e->getMessage());
                }
            }
            self::assertSame(5, $db->from(User::class)->count(), 'the transaction is still usable');
        });
    }

    public function testNestedFiltersApplyToTheirField(): void
    {
        $filter = new NestedFilter();
        $users = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id);
        self::assertCount(5, new QueryFilter()->apply($users, $filter)->toList());

        $filter->age = new Range();
        $filter->age->min = 30;
        $filter->age->max = 50;
        $filter->place = new PlaceFilter();
        $filter->place->code = 'GB';
        self::assertSame(['Ada', 'Alan'], array_column(new QueryFilter()->apply($users, $filter)->toList(), 'firstName'));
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

final class NestedFilter
{
    public ?Range $age = null;
    public ?PlaceFilter $place = null;
}

final class Range
{
    #[FilterBy(FilterOperator::GreaterThanOrEqual)]
    public ?int $min = null;

    #[FilterBy(FilterOperator::LessThanOrEqual)]
    public ?int $max = null;
}

final class PlaceFilter
{
    #[FilterBy(field: 'country.code')]
    public ?string $code = null;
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
