<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Untranslatable;

use App\User;
use Eyrie\Database;

/** A query the warmer must report. */
final readonly class BrokenQuery
{
    public function __construct(private Database $db)
    {
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function run(): array
    {
        // @phpstan-ignore method.notFound (the closure is never called: only its translation is checked)
        return $this->db->from(User::class)->where(static fn (User $u) => 'x' === $u->fullName())->toSql();
    }
}
