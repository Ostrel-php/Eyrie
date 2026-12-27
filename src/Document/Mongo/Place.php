<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\Mapping\FieldType;

/**
 * Where a member is stored.
 *
 * @internal
 */
final readonly class Place
{
    /** @param string $path from the variable, empty for the element of a list itself */
    public function __construct(public Variable $variable, public string $path, public FieldType $type)
    {
    }

    /** The field in an expression: null when it is missing. */
    public function expression(): mixed
    {
        $reference = $this->variable->reference($this->path);

        return $this->type->nullable || FieldType::LIST === $this->type->kind
            ? ['$ifNull' => [$reference, FieldType::LIST === $this->type->kind ? [] : null]]
            : $reference;
    }
}
