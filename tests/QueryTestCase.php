<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use Eyrie\Query;

abstract class QueryTestCase extends TestCase
{
    protected const string COLUMNS = 'SELECT t0."id", t0."email", t0."first_name", t0."last_name", t0."age", t0."status", t0."nickname", t0."created_at" FROM "users" t0';

    /** @return Query<User, User> */
    protected function users(): Query
    {
        return self::db()->from(User::class);
    }

    /**
     * @param list<mixed>       $params
     * @param Query<User, User> $query
     */
    protected static function assertWhere(string $where, array $params, Query $query): void
    {
        self::assertSame([self::COLUMNS.' WHERE '.$where, $params], $query->toSql());
    }
}
