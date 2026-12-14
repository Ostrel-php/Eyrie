<?php

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use Eyrie\Query;

abstract class QueryTestCase extends TestCase
{
    protected const string COLUMNS = 'SELECT t0."id", t0."email", t0."first_name", t0."last_name", t0."age", t0."status", t0."nickname", t0."created_at" FROM "users" t0';

    /** @return Query<User> */
    protected function users(): Query
    {
        return self::db()->from(User::class);
    }

    protected static function assertWhere(string $where, array $params, Query $query): void
    {
        self::assertSame([self::COLUMNS . ' WHERE ' . $where, $params], $query->toSql());
    }
}
