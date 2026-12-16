<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpStan\Fixtures;

use App\User;
use Eyrie\Database;
use Eyrie\Query;
use Eyrie\Tests\Fixtures\Filter;

trait Finds
{
    /** @return Query<User> */
    public function found(Database $db): Query
    {
        return $db->from(User::class)->where(static fn (User $u) => $u->fullName());
    }
}

/** Queries written as in an application, valid or not. */
final class Queries
{
    use Finds;

    /** @return list<mixed> */
    public function valid(Database $db): array
    {
        $min = 18;

        return [
            $db->from(User::class)->where(static fn (User $u) => $u->age > $min)->where(static fn (User $u) => $u->age < 60)->toList(),
            new Filter()->where(static fn (User $u) => $u->fullName()), // not a query
        ];
    }

    /** @return Query<User> */
    public function untranslatable(Database $db): Query
    {
        return $db->from(User::class)
            ->where(static fn (User $u) => $u->age > 18
                && 'Ada' === ucfirst($u->email))
            ->orderBy(static fn (User $u) => $u->orders);
    }

    /** @return list<int> */
    public function ambiguous(Database $db): array
    {
        return [$db->from(User::class)->where(static fn (User $u) => $u->age > 18)->count(), $db->from(User::class)->where(static fn (User $u) => $u->age < 18)->count()];
    }

    /** @return list<Broken> */
    public function mapping(Database $db): array
    {
        return $db->from(Broken::class)->where(static fn (Broken $b) => $b->id > 1)->toList();
    }

    /** @return list<Misspelled> */
    public function attribute(Database $db): array
    {
        return $db->from(Misspelled::class)->where(static fn (Misspelled $m) => $m->id > 1)->toList();
    }
}
