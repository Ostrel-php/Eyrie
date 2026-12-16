<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\MappingException;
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

    /**
     * An entity of which only the primary key is known: reading another property throws. A composite key is given by property.
     *
     * @template T of object
     *
     * @param class-string<T>                                    $class
     * @param int|string|object|array<string, int|string|object> $id
     *
     * @return T
     */
    public static function reference(string $class, int|string|object|array $id): object
    {
        $meta = Metadata::for($class);
        $reference = new \ReflectionClass($class)->newLazyGhost(static fn (): never => throw new \LogicException(\sprintf('This %s is a reference: only its primary key is known, load it to read the rest', $class)));
        foreach ($meta->keys as $property) {
            $value = \is_array($id) ? $id[$property] ?? throw new \InvalidArgumentException("The primary key of $class needs a value for \$$property") : $id;
            if (isset($meta->relations[$property])) {
                $target = $meta->relations[$property]['target'];
                $value = $value instanceof $target ? $value : self::reference($target, $value);
            } elseif (!\is_object($value)) {
                $value = Converter::fromDb($value, $meta->fields[$property]['type']);
            }
            new \ReflectionProperty($class, $property)->setRawValueWithoutLazyInitialization($reference, $value);
        }
        if (!\is_array($id) && 1 < \count($meta->keys)) {
            throw new \InvalidArgumentException("The primary key of $class is composite: give its values by property");
        }

        return $reference;
    }

    /** Sets a property, including a private or readonly one: used to attach the loaded relations. */
    public static function assign(object $entity, string $property, mixed $value): void
    {
        self::accessors($entity::class)[0]($entity, $property, $value);
    }

    /** The value of a property, null when it is not initialized. */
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
            $hooked = self::hooked($class);
            /** @var \Closure(object): array<string, mixed> $values get_object_vars() in the entity scope sees private properties */
            $values = \Closure::bind(static fn (object $entity): array => get_object_vars($entity), null, $class);
            self::$accessors[$class] = [
                \Closure::bind(static function (object $entity, string $property, mixed $value) use ($hooked): void {
                    isset($hooked[$property]) ? $hooked[$property]->setRawValue($entity, $value) : $entity->$property = $value;
                }, null, $class),
                \Closure::bind(static fn (object $entity, string $property): mixed => isset($hooked[$property]) ? ($hooked[$property]->isInitialized($entity) ? $hooked[$property]->getRawValue($entity) : null) : $entity->$property ?? null, null, $class),
                [] === $hooked ? $values : self::rawValues(...),
            ];
        }

        return self::$accessors[$class];
    }

    /**
     * The properties with hooks. They are read and written without them: a hook changes what the application sees, and
     * must not run again on a value that went through the database.
     *
     * @param class-string $class
     *
     * @return array<string, \ReflectionProperty>
     */
    private static function hooked(string $class): array
    {
        $hooked = [];
        foreach (new \ReflectionClass($class)->getProperties() as $property) {
            if ($property->hasHooks()) {
                $hooked[$property->name] = $property;
            }
        }

        return $hooked;
    }

    /** @return array<string, mixed> */
    private static function rawValues(object $entity): array
    {
        $values = [];
        foreach (get_mangled_object_vars($entity) as $name => $value) {
            $name = (string) $name;
            $values[substr($name, (int) strrpos("\0".$name, "\0"))] = $value; // "\0Class\0name" for a private property
        }

        return $values;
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
        $names = array_keys($meta->fields);
        $types = array_column($meta->fields, 'type');
        $hooked = array_intersect_key(self::hooked($meta->class), $meta->fields);
        $props = array_diff($names, array_keys($hooked));
        $hooked = array_combine(array_map(static fn (string $name) => (int) array_search($name, $names, true), array_keys($hooked)), $hooked);

        // the relations of the primary key, whose columns come after the fields
        $keys = array_map(static fn (string $property) => $meta->relation($property)['target'], \array_slice($meta->loaded, \count($names), preserve_keys: true));

        $hydrate = static function (array $row) use ($r, $props, $types, $hooked, $keys, $meta): object {
            /** @var list<int|float|string|bool|null> $row a row fetched by Database::fetchAll() */
            $entity = $r->newInstanceWithoutConstructor();
            $prop = '';
            try {
                foreach ($props as $i => $prop) {
                    $entity->$prop = Converter::fromDb($row[$i], $types[$i]);
                }
                foreach ($hooked as $i => $property) {
                    $prop = $property->name;
                    $property->setRawValue($entity, Converter::fromDb($row[$i], $types[$i]));
                }
                foreach ($keys as $i => $target) {
                    $entity->{$meta->loaded[$i]} = Hydrator::reference($target, (string) $row[$i]); // self is the entity here
                }
            } catch (MappingException $e) {
                throw new MappingException("{$r->name}::\${$prop}: {$e->getMessage()}", previous: $e);
            }

            return $entity;
        };

        // Bound to the entity scope: writes private/readonly properties without calling the constructor.
        return \Closure::bind($hydrate, null, $meta->class);
    }
}
