<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Several;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\ValueObject;

/** With private properties, and one that can be null. */
#[ValueObject]
final class Address
{
    public string $label { get => $this->street.', '.$this->city; }

    public function __construct(private string $street, public readonly string $city, #[Column(name: 'zip', type: 'VARCHAR(10)')] public ?string $postalCode = null)
    {
    }
}
