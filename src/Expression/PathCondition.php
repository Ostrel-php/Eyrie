<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

use Eyrie\Exception\InvalidArgumentException;

/**
 * The condition of wherePath(): a property known at run time, compared with a value.
 *
 * @internal
 */
final class PathCondition
{
    /** @return array{Node, list<mixed>} the condition, and the value that it captures */
    public static function of(string $path, string $operator, mixed $value, bool $ignoreCase): array
    {
        $member = new Member(0, explode('.', $path));
        if ($ignoreCase && \in_array($operator, ['startsWith', 'endsWith', 'contains'], true)) {
            $member = new Call('lower', [$member]);
            $value = \is_string($value) ? mb_strtolower($value) : $value;
        }

        return [match ($operator) {
            '=' => new Binary(Op::Eq, $member, new Captured(0)),
            '<>' => new Binary(Op::Neq, $member, new Captured(0)),
            '<' => new Binary(Op::Lt, $member, new Captured(0)),
            '<=' => new Binary(Op::Lte, $member, new Captured(0)),
            '>' => new Binary(Op::Gt, $member, new Captured(0)),
            '>=' => new Binary(Op::Gte, $member, new Captured(0)),
            'in', 'startsWith', 'endsWith', 'contains' => new Call($operator, [$member, new Captured(0)]),
            default => throw new InvalidArgumentException("wherePath() takes =, <>, <, <=, >, >=, in, startsWith, endsWith or contains: '$operator' given"),
        }, [$value]];
    }
}
