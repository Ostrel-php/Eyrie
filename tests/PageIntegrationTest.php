<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use Eyrie\Database;
use Eyrie\Exception\InvalidCursorException;
use Eyrie\Page;
use PHPUnit\Framework\Attributes\DataProvider;

/** Pages by cursor of Query::page(). */
final class PageIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
    }

    public function testCursorsGoThroughEveryPageInBothDirections(): void
    {
        $query = $this->database->from(User::class)->orderByDescending(static fn (User $u) => $u->age);
        $expected = array_column($query->orderBy(static fn (User $u) => $u->id)->toList(), 'id');

        $pages = [];
        $cursor = null;
        do {
            $page = $query->page(2, $cursor);
            $pages[] = array_column($page->items, 'id');
        } while (null !== $cursor = $page->next);
        self::assertSame(array_chunk($expected, 2), $pages);

        $back = [];
        while (null !== $cursor = $page->previous) {
            $page = $query->page(2, $cursor);
            self::assertNotNull($page->next);
            $back[] = array_column($page->items, 'id');
        }
        self::assertSame(array_reverse(\array_slice(array_chunk($expected, 2), 0, 2)), $back);
    }

    public function testThePrimaryKeyOrdersAQueryWithoutOrder(): void
    {
        $first = $this->database->from(User::class)->page(3);

        self::assertSame([1, 2, 3], array_column($first->items, 'id'));
        self::assertNull($first->previous);
        self::assertSame([4, 5], array_column($this->database->from(User::class)->page(3, $first->next)->items, 'id'));
    }

    public function testAnOrderByThePrimaryKeyIsNotRepeated(): void
    {
        $cursor = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id)->page(2)->next;

        self::assertSame([3, 4], array_column($this->database->from(User::class)->page(2, $cursor)->items, 'id'), 'both queries have the same order');
    }

    public function testAProjectionAndAnIncludeArePaginated(): void
    {
        $emails = $this->database->from(User::class)->orderByDescending(static fn (User $u) => strtolower($u->email))->select(static fn (User $u) => ['email' => $u->email]);
        $first = $emails->page(3);
        self::assertSame($emails->toList(), [...$first->items, ...$emails->page(3, $first->next)->items]);

        $users = $this->database->from(User::class)->include(static fn (User $u) => $u->country)->page(5)->items;
        self::assertSame('GB', $users[0]->country?->code);
    }

    public function testNoResultGivesAnEmptyPage(): void
    {
        self::assertEquals(new Page([], null, null), $this->database->from(User::class)->where(static fn (User $u) => $u->age > 200)->page(10));
    }

    /** @return iterable<string, array{\Closure(Database, string): mixed, class-string<\Throwable>, string}> */
    public static function invalidPages(): iterable
    {
        $invalid = 'The cursor is invalid, or was built for another sort.';
        yield 'malformed cursor' => [static fn (Database $db) => $db->from(User::class)->page(2, 'nonsense'), InvalidCursorException::class, $invalid];
        yield 'cursor of another order' => [static fn (Database $db, string $cursor) => $db->from(User::class)->orderBy(static fn (User $u) => $u->age)->page(2, $cursor), InvalidCursorException::class, $invalid];
        yield 'empty page' => [static fn (Database $db) => $db->from(User::class)->page(0), \InvalidArgumentException::class, 'A page has at least one row'];
        yield 'after take()' => [static fn (Database $db) => $db->from(User::class)->take(3)->page(2), \LogicException::class, 'A page cannot follow take(), skip() or distinct()'];
    }

    /**
     * @param \Closure(Database, string): mixed $page
     * @param class-string<\Throwable>          $exception
     */
    #[DataProvider('invalidPages')]
    public function testInvalidPagesAreRefused(\Closure $page, string $exception, string $message): void
    {
        $cursor = (string) $this->database->from(User::class)->page(2)->next;

        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $page($this->database, $cursor);
    }
}
