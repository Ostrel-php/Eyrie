<?php

declare(strict_types=1);

namespace Eyrie\Tests\Php86;

use App\User;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\QueryTestCase;

/** PHP 8.6 syntax: only loaded from PHP 8.6 on (phpunit.xml.dist). */
final class PartialApplicationTest extends QueryTestCase
{
    public function testPartialApplicationIsRejectedAsLambda(): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessageMatches('/partial function application/');
        $this->users()->where(str_starts_with(?, 'a'))->toSql();
    }

    public function testPipeIntoPartialApplication(): void
    {
        self::assertWhere('(t0."email" LIKE ?)', ['adm%'], $this->users()->where(fn(User $u) => $u->email |> str_starts_with(?, 'adm')));
    }
}
