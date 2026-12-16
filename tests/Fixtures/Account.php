<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use App\Country;
use Eyrie\Mapping\Entity;

/** The users again, with a default value for their relation. */
#[Entity(table: 'users')]
final class Account
{
    public private(set) int $id;
    public string $email;
    public ?Country $country = null;
}
