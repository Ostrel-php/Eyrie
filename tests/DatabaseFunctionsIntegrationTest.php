<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\Order;
use App\User;
use App\UserStatus;
use Eyrie\Database;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\Fixtures\Text;
use PHPUnit\Framework\Attributes\DataProvider;

use function Eyrie\Tests\Fixtures\reversed;

require_once __DIR__.'/Fixtures/Text.php';

/** Functions of the database in closures, procedures, and functions returning rows. */
final class DatabaseFunctionsIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database();
        if (self::isMysql()) {
            // the functions that PostgreSQL has; they are created before the transaction, which they would commit
            foreach (['initcap(t TEXT) RETURNS TEXT' => 'CONCAT(UPPER(LEFT(t, 1)), LOWER(SUBSTRING(t, 2)))', 'strpos(t TEXT, n TEXT) RETURNS INT' => 'LOCATE(n, t)'] as $function => $body) {
                $this->database->pdo->exec('DROP FUNCTION IF EXISTS '.strstr($function, '(', true));
                $this->database->pdo->exec("CREATE FUNCTION $function DETERMINISTIC RETURN $body");
            }
        }
        $this->database->pdo->beginTransaction();
        self::isPostgres() && $this->database->pdo->exec(<<<'SQL'
            CREATE FUNCTION older_than(min INT) RETURNS SETOF users LANGUAGE sql STABLE AS $$ SELECT * FROM users WHERE age > min $$;
            CREATE PROCEDURE raise_amounts(percent INT, INOUT changed INT DEFAULT 0) LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE orders SET amount = amount * (100 + percent) / 100;
                GET DIAGNOSTICS changed = ROW_COUNT;
            END $$;
            CREATE PROCEDURE silent(day DATE) LANGUAGE sql AS $$ DELETE FROM orders WHERE placed_at < day $$;
            SQL);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->rollBack();
        }
    }

    /** @return iterable<string, array{\Closure(User): mixed}> */
    public static function values(): iterable
    {
        $needle = 'a';
        yield 'static method' => [static fn (User $u) => Text::capitalize($u->lastName)];
        yield 'in a function, with a variable' => [static fn (User $u) => Text::position(strtolower($u->email), $needle) > 1];
        yield 'nullable result' => [static fn (User $u) => Text::unless($u->firstName, 'Ada')];
        yield 'nullable result, not equal' => [static fn (User $u) => 'Alan' !== Text::unless($u->firstName, 'Ada')];
        yield 'nullable result, negated' => [static fn (User $u) => !('Alan' === Text::unless($u->firstName, 'Ada'))];
        yield 'named arguments' => [static fn (User $u) => Text::position(needle: '@', text: $u->email)];
        yield 'function' => [static fn (User $u) => reversed($u->lastName)];
        yield 'self' => [Text::capitalized()];
    }

    /** @param \Closure(User): mixed $value */
    #[DataProvider('values')]
    public function testAFunctionWithAPhpBodyGivesTheSameValues(\Closure $value): void
    {
        $users = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id);

        self::assertSame(array_map($value, $users->toList()), $users->select($value)->toList());
    }

    public function testAnExpressionCoversTheOperators(): void
    {
        $pattern = '%EXAMPLE.ORG';
        $query = $this->database->from(User::class)->where(static fn (User $u) => Text::like($u->email, $pattern));

        self::needsPostgres('SQLite runs the PHP body');
        self::assertStringContainsString('WHERE (t0."email" ILIKE ?)', $query->toSql()[0]);
        self::assertSame(2, $query->count());
        self::assertSame(3, $this->database->from(User::class)->where(static fn (User $u) => !Text::like($u->email, $pattern))->count());
    }

    public function testACallWithoutTheEntityIsSentToTheDatabase(): void
    {
        self::needsPostgres('SQLite runs the PHP body, which throws');
        self::assertSame(5, $this->database->from(User::class)->where(static fn (User $u) => Text::like('Ada', 'a%'))->count());
    }

    public function testAnUnknownArgumentIsRefused(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage('Unknown argument other');
        $this->database->from(User::class)->where(static fn (User $u) => Text::position($u->email, other: 'a') > 0)->toSql(); // @phpstan-ignore argument.unknown, argument.missing (the closure is never called)
    }

    public function testProceduresReturnTheirParameters(): void
    {
        self::needsPostgres('SQLite has no procedure');
        self::assertSame(['changed' => 6], $this->database->call('raise_amounts', 10));
        self::assertSame(['changed' => 6], $this->database->call('raise_amounts', percent: 10));
        self::assertSame(145, $this->database->from(Order::class)->where(static fn (Order $o) => 1 === $o->id)->select(static fn (Order $o) => $o->amount)->first());
        self::assertSame([], $this->database->call('silent', new \DateTimeImmutable('2026-03-01')));
        self::assertSame(5, $this->database->from(Order::class)->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->database->call('silent(); DROP TABLE users; --');
    }

    public function testAFunctionReturningRowsIsQueriedAsItsTable(): void
    {
        self::needsPostgres('SQLite has no function returning rows');
        $older = $this->database->from(User::class, function: 'older_than', arguments: [30]);

        self::assertSame(['Ada', 'Alan', 'Grace'], array_column($older->orderBy(static fn (User $u) => $u->id)->toList(), 'firstName'));
        self::assertSame(2, $older->where(static fn (User $u) => 'GB' === $u->country?->code)->count());
        self::assertSame(162, $older->sum(static fn (User $u) => $u->age));
        self::assertTrue($older->any(static fn (User $u) => $u->age > 80));
        self::assertSame([[UserStatus::Active, 2], [UserStatus::Disabled, 1]], $older->groupBy(static fn (User $u) => $u->status, static fn (UserStatus $status, array $users) => [$status, \count($users)])->toList());
        $users = $older->include(static fn (User $u) => $u->orders)->orderBy(static fn (User $u) => $u->id)->toList();
        self::assertSame([2, 1, 0], array_map(static fn (User $u) => \count($u->orders), $users));
        self::assertSame(1, $older->where(static fn (User $u) => $u->age > 80)->update(static fn (User $u) => ['nickname' => 'old']));
        self::assertSame(['old'], $this->database->from(User::class)->where(static fn (User $u) => 'old' === $u->nickname)->select(static fn (User $u) => $u->nickname)->toList());
    }
}
