<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\DocumentQuery;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Expression\Duration;
use Eyrie\Mapping\Converter;
use Eyrie\Query;
use MongoDB\BSON\Regex;

/**
 * Fills a translated closure with the values that it captures. What depends on them is an array with the single key MARK:
 * its content tells how to write it.
 *
 * @internal
 */
final class MongoRenderer
{
    public const string MARK = "\0";

    /** @param list<mixed> $values */
    public static function render(mixed $template, array $values): mixed
    {
        if (!\is_array($template)) {
            return $template;
        }
        if (isset($template[self::MARK]) && \is_array($template[self::MARK])) {
            return self::marked(array_values($template[self::MARK]), $values);
        }
        foreach ($template as $key => $value) {
            if (\is_array($value)) {
                $template[$key] = self::render($value, $values);
            }
        }

        return $template;
    }

    /**
     * A condition for `$match`: null when every document matches, false when none does.
     *
     * @param list<mixed> $values
     *
     * @return array<mixed>|null
     */
    public static function condition(mixed $template, array $values): ?array
    {
        $condition = self::render($template, $values);

        return match (true) {
            true === $condition => null,
            false === $condition => self::NONE,
            \is_array($condition) => $condition,
            default => throw new LogicException('A condition is an array'),
        };
    }

    /** A condition that no document matches. */
    public const array NONE = ['_id' => ['$in' => []]];

    /**
     * @param list<mixed> $mark
     * @param list<mixed> $values
     */
    private static function marked(array $mark, array $values): mixed
    {
        [$kind, $a, $b, $c, $d] = $mark + [null, null, null, null, null];

        return match ($kind) {
            // conditions: true or false when the values decide them
            'and', 'or' => self::all('and' === $kind, \is_array($a) ? $a : [], $values),
            'not' => \is_bool($condition = self::render($a, $values)) ? !$condition : ['$nor' => [$condition]],
            'when' => true === self::captured($a, $values),
            'choose' => self::render(self::captured($a, $values) ? $b : $c, $values),
            'each' => self::each((bool) $a, self::captured($b, $values), $c, (bool) $d),
            'compare' => self::compare(self::text($a), self::text($b), self::render($c, $values)),
            'in' => self::field(self::text($a), ['$in' => self::list($b, $values, $c)]),
            'regex' => self::regex(self::text($a), self::text($b), self::captured($c, $values), (bool) $d),
            'elements' => \is_bool($condition = self::render($b, $values)) ? self::elements(self::text($a), $condition) : [self::text($a) => ['$elemMatch' => $condition]],
            'operators' => self::operators(\is_array($a) ? $a : [], (bool) $b, $values),
            'expression' => ['$expr' => self::render($a, $values)],
            // values
            'value' => self::value(self::captured($a, $values), \is_string($b) ? $b : null),
            'write' => self::write(self::captured($a, $values), \is_array($b) ? FieldType::import($b) : throw new LogicException('A mark has a type here'), self::text($c)),
            'list' => self::list($a, $values, $b),
            'zone' => self::zone(null === $a ? null : self::captured($a, $values)),
            'shift' => self::shift(self::render($a, $values), self::captured($b, $values), self::zone(null === $c ? null : self::captured($c, $values))),
            'substring' => self::substring(self::render($a, $values), self::render($b, $values), self::render($c, $values)),
            'characters' => self::characters(self::captured($a, $values)),
            default => throw new LogicException('Unknown mark: '.(\is_string($kind) ? $kind : '?')),
        };
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new LogicException('A mark has a text here');
    }

    /** @param list<mixed> $values */
    private static function captured(mixed $slot, array $values): mixed
    {
        return $values[\is_int($slot) ? $slot : throw new LogicException('A mark has a slot here')];
    }

    /**
     * @param array<mixed> $conditions
     * @param list<mixed>  $values
     *
     * @return array<mixed>|bool
     */
    private static function all(bool $and, array $conditions, array $values): array|bool
    {
        $operator = $and ? '$and' : '$or';
        $all = [];
        foreach ($conditions as $condition) {
            $condition = self::render($condition, $values);
            if (\is_bool($condition)) {
                if ($and !== $condition) {
                    return $condition;
                }
                continue;
            }
            \is_array($condition) && [$operator] === array_keys($condition) && \is_array($condition[$operator]) ? array_push($all, ...$condition[$operator]) : $all[] = $condition;
        }

        return match (\count($all)) {
            0 => $and,
            1 => \is_array($all[0]) ? $all[0] : throw new LogicException('A condition is an array'),
            default => [$operator => $all],
        };
    }

    /**
     * `array_any($words, fn(string $w) => ...)`: the condition for each value of PHP.
     *
     * @return array<mixed>|bool
     */
    private static function each(bool $any, mixed $elements, mixed $condition, bool $isExpression): array|bool
    {
        $conditions = [];
        foreach (\is_array($elements) ? $elements : [] as $values) {
            $conditions[] = self::render($condition, \is_array($values) ? array_values($values) : []); // see LambdaParser::each()
        }

        return $isExpression ? [$any ? '$or' : '$and' => $conditions] : self::all(!$any, $conditions, []);
    }

    /** @return array<mixed>|bool */
    private static function compare(string $path, string $operator, mixed $value): array|bool
    {
        // nothing is before nor after null: see ADR 0006
        return null === $value && !\in_array($operator, ['$eq', '$ne'], true) ? self::never($path) : self::field($path, [$operator => $value]);
    }

    /**
     * A condition on a field, or on the element of a list itself.
     *
     * @param array<mixed> $condition
     *
     * @return array<mixed>
     */
    private static function field(string $path, array $condition): array
    {
        return '' === $path ? $condition : [$path => $condition];
    }

    /** @return array<mixed>|false */
    private static function never(string $path): array|false
    {
        return '' === $path ? ['$in' => []] : false;
    }

    /** @return array<mixed>|bool */
    private static function regex(string $path, string $mode, mixed $text, bool $ignoreCase): array|bool
    {
        if (null === $text) {
            return self::never($path);
        }
        $text = \is_scalar($text) || $text instanceof \Stringable ? (string) $text : throw new InvalidArgumentException('A text is searched, '.get_debug_type($text).' given');
        if ($ignoreCase && mb_strtolower($text) !== $text) {
            return self::never($path); // a text in lower case never holds a capital letter
        }
        $pattern = (string) preg_replace('/[^\w\s\x80-\xff]/', '\\\\$0', $text);

        return self::field($path, ['$regex' => new Regex(match ($mode) {
            'startsWith' => '^'.$pattern,
            'endsWith' => $pattern.'\z',
            'equals' => '\A'.$pattern.'\z',
            default => $pattern,
        }, $ignoreCase ? 'is' : 's')]);
    }

    /** @return array<mixed>|false */
    private static function elements(string $path, bool $matches): array|false
    {
        return $matches ? [$path.'.0' => ['$exists' => true]] : false;
    }

    /**
     * Conditions on the element of a list itself, which has no field: `{ $gt: 1, $lt: 5 }`.
     *
     * @param array<mixed> $conditions
     * @param list<mixed>  $values
     *
     * @return array<mixed>
     */
    private static function operators(array $conditions, bool $isNegated, array $values): array
    {
        $operators = [];
        foreach ($conditions as $condition) {
            $rendered = self::render($condition, $values);
            foreach (\is_array($rendered) ? $rendered : [] as $operator => $value) {
                // only `$in: []` can repeat: see never()
                isset($operators[$operator]) ? $operators = ['$in' => []] : $operators[(string) $operator] = $value;
            }
        }

        return $isNegated ? ['$not' => $operators] : $operators;
    }

    /** The value that update() gives to a property. */
    private static function write(mixed $value, FieldType $type, string $name): mixed
    {
        try {
            return DocumentHydrator::write($value, $type);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("$name: {$e->getMessage()}", previous: $e);
        }
    }

    private static function value(mixed $value, ?string $hint): mixed
    {
        if ('id' === $hint && \is_string($value)) {
            throw new InvalidArgumentException("An ObjectId is compared with the text \"$value\", which it never equals: give a MongoDB\BSON\ObjectId");
        }
        if ('list' === $hint && !\is_array($value)) {
            throw new InvalidArgumentException('A list is compared with a list, '.get_debug_type($value).' given');
        }

        return DocumentHydrator::value($value);
    }

    /**
     * The values of in_array().
     *
     * @param list<mixed> $values
     * @param mixed       $class  the one of the reference compared with them, if any
     *
     * @return list<mixed>
     */
    private static function list(mixed $slot, array $values, mixed $class): array
    {
        $list = self::captured($slot, $values);
        if ($list instanceof DocumentQuery || $list instanceof Query) {
            $list = $list instanceof DocumentQuery && $class === $list->document() ? $list->keys() ?? $list->toList() : $list->toList();
        }

        // a field compared here holds a single value: it never equals an array, that `$in` refuses
        return \is_array($list) ? array_map(DocumentHydrator::value(...), array_values(array_filter($list, static fn (mixed $value) => !\is_array($value)))) : throw new InvalidArgumentException('in_array() needs a list, '.get_debug_type($list).' given');
    }

    private static function zone(mixed $zone): string
    {
        return ($zone instanceof \DateTimeZone ? $zone : (null === $zone ? Converter::zone() : throw new InvalidArgumentException('setTimezone() needs a DateTimeZone, '.get_debug_type($zone).' given')))->getName();
    }

    /**
     * A date moved as modify() does: the months are added to the first day of the month, then the days, in the time zone.
     *
     * @return array<mixed>
     */
    private static function shift(mixed $date, mixed $text, string $zone): array
    {
        $duration = (\is_string($text) ? Duration::parse($text) : null) ?? throw new InvalidArgumentException("modify() only takes durations in a query, such as '+1 month' or '-2 days 6 hours', ".(\is_string($text) ? "'$text'" : get_debug_type($text)).' given');
        $add = static fn (mixed $start, string $unit, mixed $amount): array => ['$dateAdd' => ['startDate' => $start, 'unit' => $unit, 'amount' => $amount, 'timezone' => $zone]];
        if (0 !== $duration->months) {
            $days = ['$subtract' => [['$dayOfMonth' => ['date' => '$$date', 'timezone' => $zone]], 1]];
            $start = ['$dateSubtract' => ['startDate' => '$$date', 'unit' => 'day', 'amount' => $days, 'timezone' => $zone]];
            $date = ['$let' => ['vars' => ['date' => $date], 'in' => $add($add($start, 'month', $duration->months), 'day', ['$add' => [$days, $duration->days]])]];
        } elseif (0 !== $duration->days) {
            $date = $add($date, 'day', $duration->days);
        }

        return $add($date, 'second', $duration->seconds);
    }

    /**
     * mb_substr(), whose start and length can be negative.
     *
     * @return array<mixed>
     */
    private static function substring(mixed $text, mixed $start, mixed $length): array
    {
        $start ??= 0;
        if (!\is_int($start) || (null !== $length && !\is_int($length))) {
            throw new InvalidArgumentException('mb_substr() expects integers');
        }
        $size = ['$strLenCP' => $text];
        $from = 0 <= $start ? $start : ['$max' => [0, ['$add' => [$size, $start]]]];
        $count = match (true) {
            null === $length => $size,
            0 <= $length => $length,
            default => ['$max' => [0, ['$subtract' => [['$add' => [$size, $length]], $from]]]],
        };

        return ['$substrCP' => [$text, $from, $count]];
    }

    private static function characters(mixed $characters): string
    {
        return \is_string($characters) && !str_contains($characters, '..') ? $characters : throw new InvalidArgumentException('trim() takes a text without a range of characters, such as "a..z"');
    }
}
