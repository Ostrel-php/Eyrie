<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App;

use Eyrie\Database;
use Eyrie\Query;

/** Query in a service: captures $this and self::. */
final readonly class AdultUsers
{
    private const int ADULT = 18;

    public function __construct(private Database $db, private UserStatus $status = UserStatus::Active)
    {
    }

    /** @return Query<User> */
    public function query(): Query
    {
        return $this->db->from(User::class)
            ->where(fn (User $u) => $u->age >= self::ADULT && $u->status === $this->status);
    }
}
