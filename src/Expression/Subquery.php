<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * A query on another entity that depends on the current one: `$db->from(Log::class)->any(fn(Log $l) => $l->email === $u->email)`.
 *
 * @internal
 */
final readonly class Subquery implements Node
{
    /**
     * @param class-string                              $entity
     * @param 'any'|'count'|'sum'|'average'|'min'|'max' $function
     * @param list<Lambda>                              $conditions
     * @param Lambda|null                               $selector   the value to aggregate
     */
    public function __construct(public string $entity, public string $function, public array $conditions, public ?Lambda $selector)
    {
    }
}
