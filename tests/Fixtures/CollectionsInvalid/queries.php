<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Eyrie\Database;
use Eyrie\Tests\Fixtures\CollectionsInvalid\Album;

return static fn (Database $db) => $db->from(Album::class)->include(static fn (Album $a) => $a->byUnknown)->toList(); // @phpstan-ignore eyrie.untranslatable
