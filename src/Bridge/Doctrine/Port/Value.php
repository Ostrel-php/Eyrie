<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * The entities that an expression can give.
 *
 * @internal
 */
final readonly class Value
{
    /**
     * @param list<Path>          $paths
     * @param list<Path>          $items the elements, when it is a list
     * @param array<string, self> $keys  the elements of an array by key, and the data of a form
     */
    public function __construct(public array $paths = [], public array $items = [], public array $keys = [])
    {
    }

    public static function union(self ...$values): self
    {
        $keys = [];
        foreach ($values as $value) {
            foreach ($value->keys as $key => $item) {
                $keys[$key] = isset($keys[$key]) ? self::union($keys[$key], $item) : $item;
            }
        }

        return new self(self::unique(array_merge(...array_column($values, 'paths'))), self::unique(array_merge(...array_column($values, 'items'))), $keys);
    }

    public function isEmpty(): bool
    {
        return [] === $this->paths && [] === $this->items && [] === $this->keys;
    }

    /** The value of one of its elements. */
    public function item(): self
    {
        return new self(self::unique([...$this->items, ...array_merge(...array_values(array_map(static fn (self $value) => $value->paths, $this->keys)))]));
    }

    /**
     * @param array<Path|null> $paths
     *
     * @return list<Path>
     */
    public static function unique(array $paths): array
    {
        $unique = [];
        foreach ($paths as $path) {
            if (null !== $path) {
                $unique[$path->key()] ??= $path;
            }
        }

        return array_values($unique);
    }
}
