<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Ostrel;

use Eyrie\Query;
use Ostrel\Bridge\Doctrine\FilterBy;
use Ostrel\Bridge\Doctrine\FilterOperator;

/**
 * Adds the conditions described by an Ostrel filter DTO to an Eyrie query. The DTO is the same as for the
 * Doctrine bridge of Ostrel: #[FilterBy] chooses the operator and the field, a path such as "author.name".
 */
final readonly class QueryFilter
{
    /**
     * A condition for each public property with a value: null, an empty list and an empty text are ignored.
     * Text operators ignore the case.
     *
     * @template E of object
     * @template R
     *
     * @param Query<E, R> $query
     *
     * @return Query<E, R>
     */
    public function apply(Query $query, object $filter): Query
    {
        foreach (new \ReflectionObject($filter)->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $filterBy = ($property->getAttributes(FilterBy::class)[0] ?? null)?->newInstance() ?? new FilterBy();
            if ($property->isStatic() || !$filterBy->apply || !$property->isInitialized($filter)) {
                continue;
            }
            $value = $property->getValue($filter);
            if (null === $value || [] === $value || ('' === $value && self::isText($filterBy->operator))) {
                continue;
            }
            $path = $filterBy->field ?? $property->name;
            // shortcut: nested filter objects and the range checks of the Doctrine bridge (ColumnLimits) are not supported yet
            $query = match (true) {
                \is_array($value) && FilterOperator::Equal === $filterBy->operator => $query->wherePath($path, 'in', array_values($value)),
                \is_array($value) => throw new \LogicException(\sprintf('The filter property %s::$%s is a list, which the operator %s does not support', $filter::class, $property->name, $filterBy->operator->name)),
                default => $query->wherePath($path, match ($filterBy->operator) {
                    FilterOperator::Equal => '=',
                    FilterOperator::GreaterThan => '>',
                    FilterOperator::GreaterThanOrEqual => '>=',
                    FilterOperator::LessThan => '<',
                    FilterOperator::LessThanOrEqual => '<=',
                    FilterOperator::Contains => 'contains',
                    FilterOperator::StartsWith => 'startsWith',
                }, $value, ignoreCase: true),
            };
        }

        return $query;
    }

    private static function isText(FilterOperator $operator): bool
    {
        return FilterOperator::Contains === $operator || FilterOperator::StartsWith === $operator;
    }
}
