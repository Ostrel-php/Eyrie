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
use Eyrie\Sql\SqlTranslator;

/**
 * @phpstan-import-type Plan from SqlTranslator
 *
 * @internal
 */
final class Hydrator
{
    /** @var array<class-string, \Closure(list<int|float|string|bool|null>): object> bounded by the number of entities */
    private static array $hydrators = [];
    /** @var array<string, array{0: \Closure(object, string, mixed): void, 1: \Closure(object, string): mixed, 2: \Closure(object): array<string, mixed>}> bounded by the number of entities */
    private static array $accessors = [];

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

    /** Sets a property, including a private or readonly one: used to attach the loaded relations. */
    public static function assign(object $entity, string $property, mixed $value): void
    {
        self::accessors($entity::class)[0]($entity, $property, $value);
    }

    public static function read(object $entity, string $property): mixed
    {
        return self::accessors($entity::class)[1]($entity, $property);
    }

    /**
     * The initialized properties of an entity, including private ones. An uninitialized typed property is absent.
     *
     * @return array<string, mixed>
     */
    public static function values(object $entity): array
    {
        return self::accessors($entity::class)[2]($entity);
    }

    /**
     * @param class-string $class
     *
     * @return array{0: \Closure(object, string, mixed): void, 1: \Closure(object, string): mixed, 2: \Closure(object): array<string, mixed>}
     */
    private static function accessors(string $class): array
    {
        if (!isset(self::$accessors[$class])) {
            /** @var \Closure(object): array<string, mixed> $values get_object_vars() in the entity scope sees private properties */
            $values = \Closure::bind(static fn (object $entity): array => get_object_vars($entity), null, $class);
            self::$accessors[$class] = [
                \Closure::bind(static function (object $entity, string $property, mixed $value): void {
                    $entity->$property = $value;
                }, null, $class),
                \Closure::bind(static fn (object $entity, string $property): mixed => $entity->$property, null, $class),
                $values,
            ];
        }

        return self::$accessors[$class];
    }

    /**
     * The results of a projection: objects, arrays or values.
     *
     * @param iterable<list<int|float|string|bool|null>> $rows
     * @param Plan                                       $plan
     * @param list<mixed>                                $slots
     * @param ?string                                    $keyType PHP type of the key of a group
     *
     * @return list<mixed>
     */
    public static function project(iterable $rows, array $plan, array $slots, ?string $keyType = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $key => $arg) {
                if ('k' === $arg[0]) {
                    $values[$key] = null === $keyType ? $row[0] : Converter::fromDb($row[0], $keyType);
                    continue;
                }
                if ('v' === $arg[0]) {
                    $values[$key] = $slots[$arg[1]];
                    continue;
                }
                $value = $row[$arg[1]];
                // a property selected as is keeps its PHP type, a computed column stays as the database returns it
                $values[$key] = null === $arg[2] ? $value : Converter::fromDb($value, $arg[2]);
            }
            $out[] = match ($plan['shape']) {
                'new' => new ($plan['class'] ?? throw new \LogicException('A projection into an object has no class'))(...$values),
                'array' => $values,
                default => $values[0],
            };
        }

        return $out;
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
