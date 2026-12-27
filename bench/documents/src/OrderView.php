<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Documents;

final readonly class OrderView
{
    public function __construct(public int $id, public int $total, public string $city)
    {
    }
}
