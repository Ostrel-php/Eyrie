<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Exception\UntranslatableExpression;

/**
 * The language of a database, to which LambdaCompiler translates the closures.
 *
 * @template C of array<string, mixed> the translation of a closure: an array that var_export() writes in the cache
 *
 * @phpstan-type Results array<int|string, array<string, mixed>>
 *
 * @internal
 */
interface Language
{
    /** Tells the translations of several languages apart in one cache directory. */
    public function name(): string;

    /**
     * @param 'where'|'filter'|'order'|'select'|'include'|'update'|'group' $purpose
     * @param class-string                                                 $class
     * @param Results|null                                                 $results what the closure receives instead of the class, such as results()
     * @param string                                                       $alias   the name of what the closure receives, in the translation
     *
     * @return C
     *
     * @throws UntranslatableExpression
     */
    public function translate(ParsedLambda $lambda, string $purpose, string $class, ?array $results, string $alias): array;

    /**
     * Whether a closure can take the document as a second parameter, after the element of one of its lists.
     *
     * @param Results|null $results
     */
    public static function hasDocument(?array $results): bool;

    /**
     * What the closures after elements() receive.
     *
     * @param C $list the translation of its closure
     *
     * @return Results
     *
     * @throws UntranslatableExpression when it does not give a list
     */
    public static function elements(array $list): array;

    /**
     * What the closures after groupBy() receive.
     *
     * @param C $key    the translation of its first closure
     * @param C $result the translation of its second one
     *
     * @return Results
     */
    public static function results(array $key, array $result): array;

    /**
     * The PHP type of an aggregated value: null when it stays as the database returns it.
     *
     * @param C $compiled
     *
     * @throws UntranslatableExpression when it cannot be aggregated
     */
    public static function valueType(array $compiled): ?string;
}
