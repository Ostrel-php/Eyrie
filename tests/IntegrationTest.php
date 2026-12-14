<?php

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use App\UserStatus;
use App\UserSummary;
use Eyrie\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Semantic oracle: each predicate must return the same rows in SQL
 * and when run in PHP on the loaded entities (as LINQ to Objects vs LINQ to Entities).
 */
final class IntegrationTest extends TestCase
{
    private static ?Database $db = null;

    protected function setUp(): void
    {
        if (getenv('DB_DSN') === false) {
            self::markTestSkipped('DB_DSN missing: run with docker compose run --rm php vendor/bin/phpunit');
        }
        self::$db ??= self::db(new \PDO(getenv('DB_DSN'), getenv('DB_USER'), getenv('DB_PASSWORD')));
    }

    /** @return iterable<string, array{\Closure(User): bool}> */
    public static function predicates(): iterable
    {
        $min = 18;
        $statuses = [UserStatus::Active, UserStatus::Pending];
        $none = [];
        $nick = null;
        yield 'comparison' => [fn(User $u) => $u->age >= $min];
        yield '!== on nullable column' => [fn(User $u) => $u->nickname !== 'ada'];
        yield '=== null variable' => [fn(User $u) => $u->nickname === $nick];
        yield '!== null variable' => [fn(User $u) => $u->nickname !== $nick];
        yield 'prefix with wildcards' => [fn(User $u) => str_starts_with($u->email, 'ken%_')];
        yield 'literal underscore' => [fn(User $u) => str_contains($u->email, '_')];
        yield 'in_array enums' => [fn(User $u) => in_array($u->status, $statuses, true)];
        yield 'not in empty list' => [fn(User $u) => !in_array($u->id, $none)];
        yield 'enum' => [fn(User $u) => $u->status === UserStatus::Disabled];
        yield 'date' => [fn(User $u) => $u->createdAt > new \DateTimeImmutable('2026-06-01')];
        yield 'coalesce' => [fn(User $u) => ($u->nickname ?? $u->firstName) === 'Alan'];
        yield 'lower' => [fn(User $u) => strtolower($u->lastName) === 'turing'];
        yield 'mb_strlen' => [fn(User $u) => mb_strlen($u->firstName) <= 3];
        yield 'ternary' => [fn(User $u) => ($u->age > 60 ? 'senior' : 'junior') === 'junior'];
        yield 'modulo' => [fn(User $u) => $u->age % 2 === 1];
        yield 'or / not' => [fn(User $u) => !($u->age < 30) || $u->nickname === null];
    }

    #[DataProvider('predicates')]
    public function testSqlMatchesPhpSemantics(\Closure $predicate): void
    {
        $all = self::$db->from(User::class)->toList();
        $expected = array_column(array_values(array_filter($all, $predicate)), 'id');
        $actual = array_column(self::$db->from(User::class)->where($predicate)->orderBy(fn(User $u) => $u->id)->toList(), 'id');

        sort($expected);
        self::assertSame($expected, $actual);
    }

    public function testHydratesTypedEntity(): void
    {
        $user = self::$db->from(User::class)->where(fn(User $u) => $u->email === 'grace@example.com')->first();

        self::assertInstanceOf(User::class, $user);
        self::assertSame(85, $user->age);
        self::assertSame(UserStatus::Disabled, $user->status);
        self::assertSame('amazing_grace', $user->nickname);
        self::assertEquals(new \DateTimeImmutable('2025-11-20 08:00:00+00'), $user->createdAt);
    }

    public function testProjectionIntoDto(): void
    {
        $source = 'test';
        $rows = self::$db->from(User::class)
            ->where(fn(User $u) => $u->age > 40)
            ->orderByDescending(fn(User $u) => $u->age)
            ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName, since: $u->createdAt, source: $source))
            ->toList();

        self::assertEquals([
            new UserSummary(3, 'Grace Hopper', new \DateTimeImmutable('2025-11-20 08:00:00+00'), 'test'),
            new UserSummary(2, 'Alan Turing', new \DateTimeImmutable('2026-03-05 09:30:00+00'), 'test'),
        ], $rows);
    }

    public function testScalarProjectionWithPaging(): void
    {
        $emails = self::$db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(1)->take(2)->select(fn(User $u) => $u->email)->toList();
        self::assertSame(['alan@example.com', 'grace@example.com'], $emails);
    }
}
