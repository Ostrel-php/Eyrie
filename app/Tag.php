<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ManyToMany;

#[Entity(table: 'tags')]
final class Tag
{
    /** Assigned by the database on insert. */
    public private(set) int $id;

    /** @var list<User> */
    #[ManyToMany(User::class, table: 'user_tags')]
    public array $users;

    public function __construct(public string $name)
    {
    }
}
