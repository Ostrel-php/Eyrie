<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Objects;

use Eyrie\Mapping\ValueObject;
use Eyrie\Tests\Fixtures\Category;

#[ValueObject]
final class WithEntity
{
    public Category $category;
}
