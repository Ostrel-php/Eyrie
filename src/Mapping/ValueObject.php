<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * How an object is stored. Without argument, each of its properties has its own column: `#[ValueObject]` on an amount with
 * its currency, or on an address. With them, it is converted to a single value: `#[ValueObject(from: 'fromCents', to: 'cents')]`.
 * It is set on the class of the object, or on a property when the class belongs to a library. A class with `fromString()` and
 * `__toString()` needs nothing to be stored in one column.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
final readonly class ValueObject
{
    /**
     * @param string|null $from creates the object from the value of the column: a static method (`fromString` when only $to is given), `__construct`, or `Class::method`
     * @param string|null $to   gives the value to store: a method or a property (`__toString` when only $from is given)
     */
    public function __construct(public ?string $from = null, public ?string $to = null)
    {
    }
}
