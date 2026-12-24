<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Exception\MappingException;

/**
 * A trigger of the table of an entity, created by the migrations: `#[Trigger(before: ['insert', 'update'], function: 'set_total')]`.
 * Its function is written in SQL, in the directory of the functions.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Trigger
{
    public string $name;

    /**
     * @param string       $function the function that it runs, without parentheses
     * @param list<string> $before   `insert`, `update`, `delete` or `truncate`: one of $before and $after is given
     * @param list<string> $after    the same events, for a trigger that runs after them
     * @param string|null  $name     by default, the name of the function
     * @param string|null  $when     an SQL condition, such as `NEW.price <> OLD.price`
     * @param string       $each     `row`, or `statement`
     *
     * @throws MappingException when the events, the name of the function or $each are invalid
     */
    public function __construct(
        public string $function,
        public array $before = [],
        public array $after = [],
        ?string $name = null,
        public ?string $when = null,
        public string $each = 'row',
    ) {
        $this->name = $name ?? str_replace('.', '_', $function);
        if ([] === $before xor [] === $after) {
            $unknown = array_diff([...$before, ...$after], ['insert', 'update', 'delete', 'truncate']);
        }
        if (!isset($unknown) || [] !== $unknown) {
            throw new MappingException("The trigger {$this->name} needs `before` or `after`, with 'insert', 'update', 'delete' or 'truncate'");
        }
        if (1 !== preg_match('/^[a-z_][\w$]*(\.[a-z_][\w$]*)?$/i', $function)) {
            throw new MappingException("\"$function\" is not the name of a function");
        }
        if (!\in_array($each, ['row', 'statement'], true)) {
            throw new MappingException("The trigger {$this->name} runs for each 'row' or 'statement', not '$each'");
        }
    }
}
