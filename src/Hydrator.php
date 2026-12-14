<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

final class Hydrator
{
    /** @var array<class-string, \Closure(list<int|float|string|bool|null>): object> bounded by the number of entities */
    private static array $hydrators = [];

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return \Closure(list<int|float|string|bool|null>): T
     */
    public static function for(string $class): \Closure
    {
        return self::$hydrators[$class] ??= self::build(Metadata::for($class));
    }

    private static function build(Metadata $meta): \Closure
    {
        $r = new \ReflectionClass($meta->class);
        $props = array_keys($meta->fields);
        $types = array_column($meta->fields, 'type');

        $hydrate = static function (array $row) use ($r, $props, $types): object {
            /** @var list<int|float|string|bool|null> $row a row fetched by Database::fetchAll() */
            $entity = $r->newInstanceWithoutConstructor();
            foreach ($props as $i => $prop) {
                $entity->$prop = Converter::fromDb($row[$i], $types[$i]);
            }

            return $entity;
        };

        // Bound to the entity scope: writes private/readonly properties without calling the constructor.
        return \Closure::bind($hydrate, null, $meta->class);
    }
}
