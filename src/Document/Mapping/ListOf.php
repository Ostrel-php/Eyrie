<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

/**
 * The type of the elements of a list, in an `array` property: `#[ListOf(Line::class)]`, `#[ListOf('string')]`. The queries
 * can look into the list. Without it, an `array` holds free data, stored as it is.
 *
 * @experimental the document mapper may change in a minor version
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ListOf
{
    /**
     * @param string $type a class (a value object, an enum, a date, a document, which is stored as its key), or `int`,
     *                     `float`, `string` or `bool`
     */
    public function __construct(public string $type)
    {
    }
}
