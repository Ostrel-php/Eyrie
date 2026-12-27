<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

/** @internal */
final readonly class Field
{
    /** @param string $stored the name of the field in the document */
    public function __construct(public string $property, public string $stored, public FieldType $type)
    {
    }
}
