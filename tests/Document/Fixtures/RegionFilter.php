<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private string $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return Invoice::class === $class ? fn (Invoice $i) => $i->region === $this->region : null;
    }
}
