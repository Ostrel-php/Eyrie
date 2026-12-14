<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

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
    private Database $database;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with docker compose run --rm php vendor/bin/phpunit');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
    }

    /** @return iterable<string, array{\Closure(User): bool}> */
    public static function predicates(): iterable
    {
        $min = 18;
        $statuses = [UserStatus::Active, UserStatus::Pending];
        $none = [];
        $nick = null;
        yield 'comparison' => [static fn (User $u) => $u->age >= $min];
        yield '!== on nullable column' => [static fn (User $u) => 'ada' !== $u->nickname];
        yield '=== null variable' => [static fn (User $u) => $u->nickname === $nick];
        yield '!== null variable' => [static fn (User $u) => $u->nickname !== $nick];
        yield 'prefix with wildcards' => [static fn (User $u) => str_starts_with($u->email, 'ken%_')];
        yield 'literal underscore' => [static fn (User $u) => str_contains($u->email, '_')];
        yield 'in_array enums' => [static fn (User $u) => \in_array($u->status, $statuses, true)];
        yield 'not in empty list' => [static fn (User $u) => !\in_array($u->id, $none)];
        yield 'enum' => [static fn (User $u) => UserStatus::Disabled === $u->status];
        yield 'date' => [static fn (User $u) => $u->createdAt > new \DateTimeImmutable('2026-06-01')];
        yield 'coalesce' => [static fn (User $u) => ($u->nickname ?? $u->firstName) === 'Alan'];
        yield 'lower' => [static fn (User $u) => 'turing' === strtolower($u->lastName)];
        yield 'mb_strlen' => [static fn (User $u) => mb_strlen($u->firstName) <= 3];
        yield 'ternary' => [static fn (User $u) => ($u->age > 60 ? 'senior' : 'junior') === 'junior'];
        yield 'division as in PHP' => [static fn (User $u) => $u->age / 2 > 20.25];
        yield 'modulo' => [static fn (User $u) => 1 === $u->age % 2];
        yield 'or / not' => [static fn (User $u) => !($u->age < 30) || null === $u->nickname];
    }

    #[DataProvider('predicates')]
    public function testSqlMatchesPhpSemantics(\Closure $predicate): void
    {
        $all = $this->database->from(User::class)->toList();
        $expected = array_column(array_values(array_filter($all, $predicate)), 'id');
        $actual = array_column($this->database->from(User::class)->where($predicate)->orderBy(static fn (User $u) => $u->id)->toList(), 'id');

        sort($expected);
        self::assertSame($expected, $actual);
    }

    public function testHydratesTypedEntity(): void
    {
        $user = $this->database->from(User::class)->where(static fn (User $u) => 'grace@example.com' === $u->email)->first();

        self::assertInstanceOf(User::class, $user);
        self::assertSame(85, $user->age);
        self::assertSame(UserStatus::Disabled, $user->status);
        self::assertSame('amazing_grace', $user->nickname);
        self::assertEquals(new \DateTimeImmutable('2025-11-20 08:00:00+00'), $user->createdAt);
    }

    public function testProjectionIntoDto(): void
    {
        $source = 'test';
        $rows = $this->database->from(User::class)
            ->where(static fn (User $u) => $u->age > 40)
            ->orderByDescending(static fn (User $u) => $u->age)
            ->select(static fn (User $u) => new UserSummary($u->id, label: $u->firstName.' '.$u->lastName, since: $u->createdAt, source: $source))
            ->toList();

        self::assertEquals([
            new UserSummary(3, 'Grace Hopper', new \DateTimeImmutable('2025-11-20 08:00:00+00'), 'test'),
            new UserSummary(2, 'Alan Turing', new \DateTimeImmutable('2026-03-05 09:30:00+00'), 'test'),
        ], $rows);
    }

    public function testScalarProjectionWithPaging(): void
    {
        $emails = $this->database->from(User::class)->orderBy(static fn (User $u) => $u->id)->skip(1)->take(2)->select(static fn (User $u) => $u->email)->toList();
        self::assertSame(['alan@example.com', 'grace@example.com'], $emails);
    }
}
