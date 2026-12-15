<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

/** The class of a library: its conversion is given by the properties. */
final readonly class Email
{
    public string $domain;

    public function __construct(public string $value)
    {
        $this->domain = explode('@', $value)[1] ?? '';
    }
}
