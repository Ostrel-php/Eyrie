<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

use Eyrie\Exception\UntranslatableExpression;

/**
 * The key of a group: the first parameter of the result closure of groupBy(), or one of its values when it is an array.
 *
 * @internal
 */
final readonly class GroupKey implements Node
{
    public function __construct(public string|int|null $name = null)
    {
    }

    /**
     * What the result closure reads and the key closure does not return.
     *
     * @param list<string|int>|null $keys the ones of an array, null for a single value
     */
    public static function unknown(string|int|null $name, ?array $keys): UntranslatableExpression
    {
        return new UntranslatableExpression(match (true) {
            null === $name => 'The key of the group is an array: return its values, such as $key['.var_export($keys[0] ?? 0, true).']',
            null !== $keys => 'The key of the group has no value '.var_export($name, true),
            default => 'The key of the group is a single value, and not an array',
        });
    }
}
