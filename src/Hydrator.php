<?php

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

final class Hydrator
{
    /** @var array<class-string, \Closure(list<mixed>): object> bounded by the number of entities */
    private static array $hydrators = [];

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return \Closure(list<mixed>): T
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

        // Bound to the entity scope: writes private/readonly properties without calling the constructor.
        return \Closure::bind(static function (array $row) use ($r, $props, $types): object {
            $entity = $r->newInstanceWithoutConstructor();
            foreach ($props as $i => $prop) {
                $entity->$prop = Converter::fromDb($row[$i], $types[$i]);
            }
            return $entity;
        }, null, $meta->class);
    }
}
