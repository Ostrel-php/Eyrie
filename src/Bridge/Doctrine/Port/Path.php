<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * An entity reached from another one: `$post->author`, or `$posts[]->comments[]` for the ones of a list.
 *
 * @internal
 */
final readonly class Path
{
    /** An element of a list or of a collection. */
    public const string ITEM = '[]';
    /** Any property. */
    public const string ANY = '*';

    /** A longer path comes from a loop on a tree. */
    private const int LIMIT = 6;

    /** @param list<string> $steps the names of the properties */
    public function __construct(public Root $root, public array $steps = [])
    {
    }

    /** @param list<string>|string $steps */
    public function with(array|string $steps): ?self
    {
        $all = [...$this->steps, ...(array) $steps];

        return self::LIMIT < \count(array_diff($all, [self::ITEM])) ? null : new self($this->root, $all);
    }

    public function key(): string
    {
        return spl_object_id($this->root).':'.implode('.', $this->steps);
    }
}
