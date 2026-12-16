<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * The durations accepted by `modify()`: numbers and units, such as `+1 month` or `-2 days 6 hours`.
 *
 * @internal
 */
final readonly class Duration
{
    private function __construct(public string $text, public int $months, public int $days, public int $seconds)
    {
    }

    /** @return self|null null for what is not a duration, such as `first day of next month` */
    public static function parse(string $text): ?self
    {
        if ('' === trim($text) || 1 !== preg_match('/^(\s*[+-]?\s*\d+\s*(sec|second|min|minute|hour|day|week|month|year)s?(?=$|[\s+-]))+\s*$/i', $text)) {
            return null;
        }
        preg_match_all('/([+-]?)\s*(\d+)\s*([a-z]+)/i', $text, $matches, \PREG_SET_ORDER);
        $months = $days = $seconds = 0;
        foreach ($matches as [, $sign, $number, $unit]) {
            $number = ('-' === $sign ? -1 : 1) * (int) $number;
            match (rtrim(strtolower($unit), 's')) {
                'year' => $months += 12 * $number,
                'month' => $months += $number,
                'week' => $days += 7 * $number,
                'day' => $days += $number,
                'hour' => $seconds += 3600 * $number,
                'min', 'minute' => $seconds += 60 * $number,
                default => $seconds += $number,
            };
        }

        return new self($text, $months, $days, $seconds);
    }
}
