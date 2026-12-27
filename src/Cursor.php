<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\InvalidCursorException;

/**
 * The cursors of Page: a text of a URL, which holds the sorted values of a result.
 *
 * @internal
 */
final class Cursor
{
    /**
     * @return array{list<int|float|string|bool|null>, bool} sorted values of the row, and whether the page is before it
     *
     * @throws InvalidCursorException
     */
    public static function decode(string $cursor, string $order): array
    {
        $decoded = json_decode(base64_decode(strtr($cursor, '-_', '+/'), true) ?: 'null', true, 3);
        $position = \is_array($decoded) ? $decoded['position'] ?? null : null;
        if (!\is_array($decoded) || ($decoded['order'] ?? null) !== $order || !\is_array($position) || !array_is_list($position)
            || array_any($position, static fn (mixed $value) => null !== $value && !\is_scalar($value))) {
            throw new InvalidCursorException();
        }

        /** @var list<int|float|string|bool|null> $position checked above */
        $backward = true === ($decoded['backward'] ?? null);

        return [$position, $backward];
    }

    /** @param list<int|float|string|bool|null> $position */
    public static function encode(string $order, array $position, bool $backward): string
    {
        return rtrim(strtr(base64_encode(json_encode(['order' => $order, 'position' => $position, 'backward' => $backward], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)), '+/', '-_'), '=');
    }
}
