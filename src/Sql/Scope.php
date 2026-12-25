<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Mapping\Metadata;

/**
 * The table read by the parameter of a closure, with the joins that its navigations need.
 *
 * @internal
 */
final class Scope
{
    /** @var array<string, string> SQL by alias */
    public array $joins = [];
    /** @var array<string, class-string> the entity of each join, by alias */
    public array $joined = [];
    /** @var array<string, true> the joins of a relation that cannot be null, by alias */
    public array $required = [];
    /** Nothing but the primary key was read from the element of a many-to-many collection: the link table is enough. */
    public bool $linked;

    /**
     * @param string|null                                               $key     the column of the link table holding the primary key of the element, in a many-to-many collection
     * @param array<int|string, array{sql: string, type: ?string}>|null $columns the values of a result of groupBy(), by property or key: it has no entity then
     */
    public function __construct(private readonly ?Metadata $meta, public readonly string $alias, public readonly ?string $key = null, public readonly ?array $columns = null)
    {
        $this->linked = null !== $key;
    }

    public function meta(): Metadata
    {
        return $this->meta ?? throw new UntranslatableExpression('The result of groupBy() has no relation');
    }

    /**
     * A value of a result of groupBy(): its property or key, or the result itself when the path is empty.
     *
     * @param array<int|string, array{sql: string, type: ?string}> $columns
     * @param list<string>                                         $path
     *
     * @return array{sql: string, type: ?string}
     */
    public static function value(array $columns, array $path): array
    {
        return 1 < \count($path) ? throw new UntranslatableExpression('Only the values of the result of groupBy() can be read, not theirs') : $columns[$path[0] ?? ''] ?? throw new UntranslatableExpression(\sprintf('%s is not computed by the database in the result of groupBy(): only the values given to the keys of an array, or to the promoted parameters of a constructor, can be used after it', $path[0] ?? 'This result'));
    }
}
