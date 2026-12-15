<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

/**
 * How an object is stored in a column: `#[ValueObject(from: 'fromCents', to: 'cents')]`. It is set on the class of the
 * object, or on a property when the class belongs to a library. A class with `fromString()` and `__toString()` needs nothing.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
final readonly class ValueObject
{
    /**
     * @param string $from creates the object from the value of the column: a static method, `__construct`, or `Class::method`
     * @param string $to   gives the value to store: a method or a property
     */
    public function __construct(public string $from = 'fromString', public string $to = '__toString')
    {
    }
}
