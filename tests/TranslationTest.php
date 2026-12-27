<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\AdultUsers;
use App\Order;
use App\User;
use App\UserStatus;
use App\UserSummary;
use Eyrie\Database;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Query;

final class TranslationTest extends QueryTestCase
{
    private int $limit = 30;

    public function testCapturedVariableBecomesParameter(): void
    {
        $min = 18;
        self::assertWhere('(t0."age" >= ?)', [18], $this->users()->where(static fn (User $u) => $u->age >= $min));
    }

    public function testNumericAndBooleanLiteralsAreInlined(): void
    {
        self::assertWhere('((t0."age" > 18) AND (t0."age" < 99.5))', [], $this->users()->where(static fn (User $u) => $u->age > 18 && $u->age < 99.5));
    }

    public function testStringLiteralIsAParameter(): void
    {
        self::assertWhere('(t0."email" = ?)', ['a@b.c'], $this->users()->where(static fn (User $u) => 'a@b.c' === $u->email));
    }

    public function testNullLiteral(): void
    {
        self::assertWhere('(t0."nickname" IS NULL)', [], $this->users()->where(static fn (User $u) => null === $u->nickname));
        self::assertWhere('(t0."nickname" IS NOT NULL)', [], $this->users()->where(static fn (User $u) => null !== $u->nickname));
    }

    public function testCapturedNullSwitchesToIsNullAtRuntime(): void
    {
        // same lambda (same compiled artifact), two values: the SQL adapts at run time
        $byNick = fn (?string $nick) => $this->users()->where(static fn (User $u) => $u->nickname === $nick);
        self::assertWhere('(t0."nickname" IS NULL)', [], $byNick(null));
        self::assertWhere('(t0."nickname" = ?)', ['ada'], $byNick('ada'));
    }

    public function testNotEqualOnNullableColumnKeepsPhpSemantics(): void
    {
        self::assertWhere('(t0."nickname" <> ? OR t0."nickname" IS NULL)', ['ada'], $this->users()->where(static fn (User $u) => 'ada' !== $u->nickname));
        self::assertWhere('(t0."age" <> ?)', [3], $this->users()->where(static fn (User $u) => $u->age != (1 + 2)));
    }

    public function testLogicalOperatorsAndNegation(): void
    {
        $a = 1;
        $b = 2;
        self::assertWhere(
            '(((t0."age" = ?) OR (t0."age" = ?)) AND NOT ((t0."id" > 50)))',
            [1, 2],
            $this->users()->where(static fn (User $u) => ($u->age == $a || $u->age == $b) && !($u->id > 50)),
        );
    }

    public function testNegationOfAnUnknownConditionIsTrue(): void
    {
        self::assertWhere('((t0."nickname" = ?) IS NOT TRUE)', ['ada'], $this->users()->where(static fn (User $u) => !('ada' === $u->nickname)));

        // a non-nullable column keeps a NOT that an index can serve, unless the captured value is null
        $olderThan = fn (?int $age) => $this->users()->where(static fn (User $u) => !($u->age > $age));
        self::assertWhere('NOT ((t0."age" > ?))', [18], $olderThan(18));
        self::assertWhere('((t0."age" > ?) IS NOT TRUE)', [null], $olderThan(null));
    }

    public function testConditionUsedAsAValueIsNeverNull(): void
    {
        self::assertSame(
            'SELECT ((t0."nickname" = ?) IS TRUE), (t0."age" > 18) FROM "users" t0',
            $this->users()->select(static fn (User $u) => ['ada' => 'ada' === $u->nickname, 'adult' => $u->age > 18])->toSql()[0],
        );
    }

    public function testTextFunctionsWithAColumnDoNotUseLike(): void
    {
        self::assertWhere('(POSITION(t0."first_name" IN t0."email") > 0)', [], $this->users()->where(static fn (User $u) => str_contains($u->email, $u->firstName)));
        self::assertWhere('(LEFT(t0."email", CHAR_LENGTH(t0."first_name")) = t0."first_name")', [], $this->users()->where(static fn (User $u) => str_starts_with($u->email, $u->firstName)));
        self::assertWhere('(RIGHT(t0."email", CHAR_LENGTH(t0."first_name")) = t0."first_name")', [], $this->users()->where(static fn (User $u) => str_ends_with($u->email, $u->firstName)));
    }

    public function testAConditionOfPhpIsDecidedInPhp(): void
    {
        $matching = fn (?string $search) => $this->users()->where(static fn (User $u) => null === $search || str_contains($u->email, $search));
        self::assertWhere('TRUE', [], $matching(null));
        self::assertWhere('(t0."email" LIKE ?)', ['%a%'], $matching('a'));

        $adults = fn (bool $only) => $this->users()->where(static fn (User $u) => !($only && $u->age >= 18));
        self::assertWhere('NOT (FALSE)', [], $adults(false));
        self::assertWhere('NOT ((t0."age" >= 18))', [], $adults(true));

        $sorted = fn (?int $max) => $this->users()->where(static fn (User $u) => null === $max ? $u->age > 18 : $u->age < $max);
        self::assertWhere('(t0."age" > 18)', [], $sorted(null));
        self::assertWhere('(t0."age" < ?)', [30], $sorted(30));
    }

    public function testClassicClosureWithUse(): void
    {
        $min = 21;
        self::assertWhere('(t0."age" > ?)', [21], $this->users()->where(static function (User $u) use ($min) {
            return $u->age > $min;
        }));
    }

    public function testLikeFunctionsEscapeWildcards(): void
    {
        $prefix = 'ken%_';
        self::assertWhere('(t0."email" LIKE ?)', ['ken\%\_%'], $this->users()->where(static fn (User $u) => str_starts_with($u->email, $prefix)));
        self::assertWhere('(t0."email" LIKE ?)', ['%.org'], $this->users()->where(static fn (User $u) => str_ends_with($u->email, '.org')));
        self::assertWhere('(t0."email" LIKE ?)', ['%min%'], $this->users()->where(static fn (User $u) => str_contains($u->email, 'min')));
    }

    public function testInArrayIsOneArrayParameter(): void
    {
        $ids = [3, 1, 2];
        self::assertWhere('(t0."id" = ANY(?))', ['{3,1,2}'], $this->users()->where(static fn (User $u) => \in_array($u->id, $ids, true)));

        $none = [];
        self::assertWhere('(t0."id" = ANY(?))', ['{}'], $this->users()->where(static fn (User $u) => \in_array($u->id, $none)));

        $names = ['a"b', 'c\\d', 'e,f', null];
        self::assertWhere('(t0."nickname" = ANY(?) OR t0."nickname" IS NULL)', ['{"a\"b","c\\\\d","e,f"}'], $this->users()->where(static fn (User $u) => \in_array($u->nickname, $names, true)));
    }

    public function testInArrayConvertsEnums(): void
    {
        $statuses = [UserStatus::Active, UserStatus::Pending];
        self::assertWhere('(t0."status" = ANY(?))', ['{"active","pending"}'], $this->users()->where(static fn (User $u) => \in_array($u->status, $statuses)));
    }

    public function testStringFunctions(): void
    {
        self::assertWhere(
            '((LOWER(t0."email") = ?) AND (CHAR_LENGTH(BTRIM(t0."last_name", E\' \n\r\t\x0B\')) > OCTET_LENGTH(t0."first_name")))',
            ['x'],
            $this->users()->where(static fn (User $u) => 'x' === strtolower($u->email) && mb_strlen(trim($u->lastName)) > \strlen($u->firstName)),
        );
    }

    public function testEnumAndObjectsAreEvaluatedLocally(): void
    {
        self::assertWhere('(t0."status" = ?)', ['disabled'], $this->users()->where(static fn (User $u) => UserStatus::Disabled === $u->status));

        [$sql, $params] = $this->users()->where(static fn (User $u) => $u->createdAt > new \DateTimeImmutable('2026-01-01 00:00:00+00:00'))->toSql();
        self::assertSame(self::COLUMNS.' WHERE (t0."created_at" > ?)', $sql);
        self::assertSame(['2026-01-01 00:00:00.000000+00:00'], $params);
    }

    public function testMethodCallOnCapturedObjectAndThisAndSelf(): void
    {
        self::assertWhere('(t0."age" < ?)', [30], $this->users()->where(fn (User $u) => $u->age < $this->limit));

        $filter = new class {
            public function minAge(): int
            {
                return 7;
            }
        };
        self::assertWhere('(t0."age" > ?)', [7], $this->users()->where(static fn (User $u) => $u->age > $filter->minAge()));

        $service = new AdultUsers(self::db(), UserStatus::Pending);
        self::assertSame(
            [self::COLUMNS.' WHERE ((t0."age" >= ?) AND (t0."status" = ?))', [18, 'pending']],
            $service->query()->toSql(),
        );
    }

    public function testArithmeticConcatCoalesceTernary(): void
    {
        $sep = ' ';
        self::assertWhere(
            '(((t0."age" + 1) * 2) > ?)',
            [40],
            $this->users()->where(static fn (User $u) => ($u->age + 1) * 2 > 40 * 1),
        );
        self::assertWhere(
            '(((t0."first_name" || ?) || t0."last_name") = ?)',
            [' ', 'Ada Lovelace'],
            $this->users()->where(static fn (User $u) => 'Ada Lovelace' === $u->firstName.$sep.$u->lastName),
        );
        self::assertWhere(
            '(COALESCE(t0."nickname", t0."first_name") = ?)',
            ['ada'],
            $this->users()->where(static fn (User $u) => ($u->nickname ?? $u->firstName) === 'ada'),
        );
        self::assertWhere(
            '(CASE WHEN (t0."age" > 60) THEN ? ELSE ? END = ?)',
            ['senior', 'junior', 'senior'],
            $this->users()->where(static fn (User $u) => ($u->age > 60 ? 'senior' : 'junior') === 'senior'),
        );
    }

    public function testExpressionIndependentOfEntityIsOneParameter(): void
    {
        $enabled = false;
        self::assertWhere('?', [false], $this->users()->where(static fn (User $u) => $enabled));
    }

    public function testSeveralWheresOrderingAndPaging(): void
    {
        $min = 18;
        $domain = 'example.com';
        $query = $this->users()
            ->where(static fn (User $u) => $u->age >= $min)
            ->where(static fn (User $u) => str_ends_with($u->email, $domain))
            ->orderByDescending(static fn (User $u) => $u->createdAt)
            ->orderBy(static fn (User $u) => strtolower($u->lastName))
            ->skip(20)
            ->take(10);

        self::assertSame([
            self::COLUMNS.' WHERE (t0."age" >= ?) AND (t0."email" LIKE ?) ORDER BY t0."created_at" DESC, LOWER(t0."last_name") ASC LIMIT 10 OFFSET 20',
            [18, '%example.com'],
        ], $query->toSql());
    }

    public function testQueriesAreImmutable(): void
    {
        $base = $this->users();
        $filtered = $base->where(static fn (User $u) => $u->age > 1);
        self::assertSame(self::COLUMNS, $base->toSql()[0]);
        self::assertNotSame($base, $filtered);
    }

    public function testProjectionIntoDto(): void
    {
        $source = 'api';
        [$sql, $params] = $this->users()
            ->select(static fn (User $u) => new UserSummary($u->id, label: $u->firstName.' '.$u->lastName, since: $u->createdAt, source: $source))
            ->toSql();

        self::assertSame('SELECT t0."id", ((t0."first_name" || ?) || t0."last_name"), t0."created_at" FROM "users" t0', $sql);
        self::assertSame([' '], $params);
    }

    public function testProjectionIntoArrayAndScalar(): void
    {
        self::assertSame(
            'SELECT t0."id", UPPER(t0."email") FROM "users" t0',
            $this->users()->select(static fn (User $u) => ['id' => $u->id, 'email' => strtoupper($u->email)])->toSql()[0],
        );
        self::assertSame('SELECT t0."email" FROM "users" t0', $this->users()->select(static fn (User $u) => $u->email)->toSql()[0]);
    }

    public function testMethodCallOnEntityIsRejected(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/Expression cannot be translated to SQL: `\$u->fullName\(\)` \(.*TranslationTest\.php:\d+\)/');
        // @phpstan-ignore method.notFound (the closure is never called: only its translation is checked)
        $this->users()->where(static fn (User $u) => 'x' === $u->fullName())->toSql();
    }

    public function testUnknownFunctionIsRejected(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/Function cannot be translated to SQL: `ucfirst\(\$u->email\)`/');
        $this->users()->where(static fn (User $u) => 'X' === ucfirst($u->email))->toSql();
    }

    public function testFunctionsOnTheListsOfADocumentAreRejected(): void
    {
        foreach ([
            static fn (User $u) => 2 === \count(array_filter($u->orders, static fn (Order $o) => $o->amount > 5)),
            static fn (User $u) => 5 < array_sum(array_column($u->orders, 'amount')),
            static fn (User $u) => [...$u->orders] === $u->orders,
        ] as $condition) {
            try {
                $this->users()->where($condition)->toSql();
                self::fail('The database has no list');
            } catch (UntranslatableExpression $e) {
                self::assertStringContainsString('in the closure of a document', $e->getMessage());
            }
        }
    }

    public function testClosureWithStatementsIsRejected(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/single `return <expression>;`/');
        $this->users()->where(static function (User $u) {
            $x = 1;

            return $u->age > $x;
        })->toSql();
    }

    public function testUnmappedPropertyIsRejected(): void
    {
        $this->expectException(MappingException::class);
        // @phpstan-ignore property.notFound (the closure is never called: only its translation is checked)
        $this->users()->where(static fn (User $u) => 'x' === $u->password)->toSql();
    }

    public function testTheClosuresOfAChainAreToldApartByTheirOrder(): void
    {
        $query = fn (): Query => $this->users()->where(static fn (User $u) => $u->age > 1)->where(static fn (User $u) => $u->age < 9)->orderBy(static fn (User $u) => $u->age)->orderByDescending(static fn (User $u) => $u->id);

        $sql = 'WHERE (t0."age" > 1) AND (t0."age" < 9) ORDER BY t0."age" ASC, t0."id" DESC';
        self::assertStringEndsWith($sql, $query()->toSql()[0]);
        self::assertStringEndsWith($sql, $query()->toSql()[0], 'from the cache');
        self::assertStringEndsWith($sql, new Database(static fn () => throw new \LogicException('not connected'), self::cacheDir())->from(User::class)->where(static fn (User $u) => $u->age > 1)->where(static fn (User $u) => $u->age < 9)->orderBy(static fn (User $u) => $u->age)->orderByDescending(static fn (User $u) => $u->id)->toSql()[0]);
    }

    public function testTheNavigationsOfAChainAreToldApart(): void
    {
        $sql = $this->db()->from(Order::class)->include(static fn (Order $o) => $o->user)->include(static fn (Order $o) => $o->user->country)->toSql()[0];

        self::assertStringContainsString('"t0.user.country"."code"', $sql);
    }

    public function testClosuresGivenToPhpOrWithAnotherTypeAreNotConfused(): void
    {
        $users = [];
        self::assertSame([[], '(t0."age" > 1)'], [array_map(static fn (User $u) => $u->email, $users), explode(' WHERE ', $this->users()->where(static fn (User $u) => $u->age > 1)->toSql()[0])[1]]);
        self::assertStringNotContainsString($this->db()->from(Order::class)->where(static fn (Order $x) => $x->amount > 1)->toSql()[0], $this->users()->where(static fn (User $x) => $x->age > 1)->toSql()[0]);
    }

    public function testClosuresNestedInAComputedValueKeepTheirVariables(): void
    {
        $users = [(object) ['id' => 3], (object) ['id' => 5]];
        $min = 2;
        self::assertWhere('(t0."id" = ANY(?))', ['{3,5}'], $this->users()->where(static fn (User $u) => \in_array($u->id, array_map(static fn (object $x) => $x->id, $users), true)));
        self::assertWhere('(t0."id" = ANY(?))', ['{3}'], $this->users()->where(static fn (User $u) => \in_array($u->id, array_filter([1, 2, 3], static function (int $i) use ($min): bool {
            $twice = array_sum(array_map(static fn (int $x) => $x * $min, [$i]));

            return $twice > $min * 2;
        }), true)));
    }

    public function testClosuresOfTwoQueriesOnSameLineAreRejected(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/put them on separate lines/');
        [$this->users()->where(static fn (User $u) => $u->age > 1)->toSql(), $this->users()->where(static fn (User $u) => $u->age < 9)->toSql()];
    }

    public function testAChainRunInALoopIsRejected(): void
    {
        $query = $this->users();
        foreach ([1, 2] as $_) {
            $query = $query->where(static fn (User $u) => $u->age > 1)->where(static fn (User $u) => $u->age < 9);
        }
        $this->expectException(UntranslatableExpression::class);
        $query->toSql();
    }

    public function testSameLineLambdasAreDisambiguatedByCapturedVariables(): void
    {
        $a = 1;
        $b = 9;
        self::assertWhere('(t0."age" > ?) AND (t0."age" < ?)', [1, 9], $this->users()->where(static fn (User $u) => $u->age > $a)->where(static fn (User $u) => $u->age < $b));
    }

    public function testSameLineLambdasAreDisambiguatedByOperator(): void
    {
        self::assertSame(
            'SELECT t0."email" FROM "users" t0 WHERE (t0."age" > 1) ORDER BY t0."id" ASC',
            $this->users()->where(static fn (User $u) => $u->age > 1)->orderBy(static fn (User $u) => $u->id)->select(static fn (User $u) => $u->email)->toSql()[0],
        );
    }

    public function testIdenticalLambdasOnSameLineAreAccepted(): void
    {
        self::assertWhere('(t0."age" > 1) AND (t0."age" > 1)', [], $this->users()->where(static fn (User $u) => $u->age > 1)->where(static fn (User $u) => $u->age > 1));
    }

    public function testMultiLineLambda(): void
    {
        $min = 3;
        self::assertWhere('((t0."age" > ?) AND (t0."nickname" IS NOT NULL))', [3], $this->users()->where(
            static fn (User $u) => $u->age > $min
                && null !== $u->nickname,
        ));
    }
}
