<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Several;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

/** Its primary key is a relation to an entity with a composite one. */
#[Entity(table: 'reminders')]
final class Reminder
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Invoice $invoice,
        public string $text,
    ) {
    }
}
