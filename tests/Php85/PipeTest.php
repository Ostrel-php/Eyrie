<?php

declare(strict_types=1);

namespace Eyrie\Tests\Php85;

use App\User;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\QueryTestCase;

/** PHP 8.5 syntax: only loaded from PHP 8.5 on (phpunit.xml.dist). */
final class PipeTest extends QueryTestCase
{
    public function testPipeOperator(): void
    {
        $suffix = '.org';
        self::assertWhere(
            '((LOWER(BTRIM(t0."email", E\' \n\r\t\x0B\')) = ?) AND (t0."email" LIKE ?))',
            ['a@b.c', '%.org'],
            $this->users()->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === 'a@b.c'
                && ($u->email |> (fn(string $e) => str_ends_with($e, $suffix)))),
        );
    }

    public function testPipeOnLocalValueIsEvaluatedInPhp(): void
    {
        $email = '  A@B.C ';
        self::assertWhere('(t0."email" = ?)', ['a@b.c'], $this->users()->where(fn(User $u) => $u->email === ($email |> trim(...) |> strtolower(...))));
    }

    public function testPipeIntoUnsupportedCallableIsRejected(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/Only `\|> f\(\.\.\.\)`/');
        $lower = strtolower(...);
        $this->users()->where(fn(User $u) => ($u->email |> $lower) === 'x')->toSql();
    }
}
