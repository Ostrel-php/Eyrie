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
 * What #[Index] and #[Unique] have in common.
 *
 * @internal
 */
trait IndexOptions
{
    /** @var list<string> */
    public readonly array $properties;
    /** An SQL condition: only the rows matching it are in the index. */
    public readonly ?string $where;
    /** The method of the index, such as `gin` or `gist`. */
    public readonly ?string $using;
    /** SQL to index instead of properties, such as `lower(email)`. */
    public readonly ?string $expression;

    /**
     * @param string ...$properties the names of the properties, on an entity, then the options by name: `where` (an SQL
     *                              condition: only the matching rows are indexed), `using` (the method, such as `gin`, on
     *                              PostgreSQL) and `expression` (SQL to index instead of properties, such as `lower(email)`)
     *
     * @throws MappingException when an option is unknown, or both properties and an expression are given
     */
    public function __construct(string ...$properties)
    {
        $options = array_filter($properties, is_string(...), \ARRAY_FILTER_USE_KEY);
        $unknown = array_diff(array_keys($options), ['where', 'using', 'expression']);
        if ([] !== $unknown) {
            throw new MappingException('Unknown option of an index: '.implode(', ', $unknown));
        }
        $this->properties = array_values(array_diff_key($properties, $options));
        $this->where = $options['where'] ?? null;
        $this->using = $options['using'] ?? null;
        $this->expression = $options['expression'] ?? null;
        if (null !== $this->expression && [] !== $this->properties) {
            throw new MappingException('An index has properties or an expression, not both');
        }
        if (null !== $this->using && 1 !== preg_match('/^[a-z]\w*$/i', $this->using)) {
            throw new MappingException("\"{$this->using}\" is not the method of an index");
        }
    }
}
