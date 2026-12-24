<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Filters;

use App\User;
use Eyrie\Filter;

/** The users of a country, as a tenant would be. */
final readonly class UsersOf implements Filter
{
    public function __construct(private string $code)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            User::class => fn (User $u) => $u->country?->code === $this->code,
            default => null,
        };
    }
}
