<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Schema\Indexes;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Unique;

#[Entity(table: 'contacts')]
#[Index('name', 'city')]
#[Index('name', where: 'city IS NOT NULL')]
#[Index(expression: 'lower(email), city')]
#[Unique('email', where: 'active')]
final class Contact
{
    public private(set) int $id;

    public function __construct(
        public string $name,
        public ?string $city,
        public string $email,
        public bool $active,
        #[Column(type: 'jsonb')]
        #[Index(using: 'gin')]
        public string $details,
    ) {
    }
}
