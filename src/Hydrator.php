<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Sql\Dialect;
use Eyrie\Sql\SqlTranslator;

/**
 * @phpstan-import-type Plan from SqlTranslator
 *
 * @internal
 */
final class Hydrator
{
    /** @var array<string, array<class-string, \Closure(list<int|float|string|bool|null>): object>> by driver and class, bounded by the number of entities */
    private static array $hydrators = [];
    /** @var array<string, \Closure(list<int|float|string|bool|null>, int, bool=): ?object> bounded by the number of properties holding a value object */
    private static array $objects = [];
    /** @var array<string, array{0: \Closure(object, string, mixed): void, 1: \Closure(object, string): mixed, 2: \Closure(object): array<string, mixed>}> bounded by the number of entities */
    private static array $accessors = [];
    /** @var \WeakMap<object, array<string, true>>|null see hide() */
    private static ?\WeakMap $hidden = null;

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return \Closure(list<int|float|string|bool|null>): T
     */
    public static function for(string $class, Dialect $dialect): \Closure
    {
        return self::$hydrators[$dialect->driver()][$class] ??= self::build(Metadata::for($class), $dialect);
    }

    /**
     * An entity of which only the primary key is known: reading another property throws. A composite key is given by property.
     *
     * @template T of object
     *
     * @param class-string<T>                $class
     * @param int|string|object|array<mixed> $id    by property for a composite key, which may hold another one
     *
     * @return T
     */
    public static function reference(string $class, int|string|object|array $id): object
    {
        $meta = Metadata::for($class);
        $reference = new \ReflectionClass($class)->newLazyGhost(
            static fn (): never => throw new LogicException(\sprintf('This %s is a reference: only its primary key is known, load it to read the rest', $class)),
            \ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE, // a user of the session may refer to its tenant
        );
        foreach ($meta->keys as $property) {
            $value = \is_array($id) ? $id[$property] ?? null : $id;
            if (!\is_int($value) && !\is_string($value) && !\is_object($value) && !\is_array($value)) {
                throw new InvalidArgumentException("The primary key of $class needs a value for \$$property");
            }
            if (isset($meta->relations[$property])) {
                $target = $meta->relations[$property]['target'];
                $value = $value instanceof $target ? $value : self::reference($target, $value);
            } elseif (\is_array($value)) {
                throw new InvalidArgumentException("The primary key of $class needs a single value for \$$property");
            } elseif (!\is_object($value)) {
                $value = Converter::fromDb($value, $meta->fields[$property]['type']);
            }
            new \ReflectionProperty($class, $property)->setRawValueWithoutLazyInitialization($reference, $value);
        }
        if (!\is_array($id) && 1 < \count($meta->keys)) {
            throw new InvalidArgumentException("The primary key of $class is composite: give its values by property");
        }

        return $reference;
    }

    /**
     * The properties that a write gives to each entity (its version, its date of deletion, its values computed by the
     * database), to put back with restore() when the transaction fails. A reference keeps nothing.
     *
     * @param list<object>                                     $entities
     * @param (\Closure(class-string): list<string|null>)|null $written  the properties of a class that a write gives, the ones of an entity by default
     *
     * @return list<array<string, mixed>>
     */
    public static function snapshot(array $entities, ?\Closure $written = null): array
    {
        $written ??= self::writtenProperties(...);

        return array_map(static function (object $entity) use ($written): array {
            if (new \ReflectionClass($entity)->isUninitializedLazyObject($entity)) {
                return [];
            }

            return array_intersect_key(self::values($entity), array_flip(array_filter($written($entity::class))));
        }, $entities);
    }

    /**
     * @param class-string $class
     *
     * @return list<string|null>
     */
    private static function writtenProperties(string $class): array
    {
        $meta = Metadata::for($class);

        return [$meta->version, $meta->softDelete, ...$meta->generated];
    }

    /**
     * Puts back the properties of snapshot() that a rolled back write changed. It never throws: the error of the write is
     * the one to report.
     *
     * @param list<object>               $entities
     * @param list<array<string, mixed>> $snapshot
     */
    public static function restore(array $entities, array $snapshot): void
    {
        foreach ($entities as $i => $entity) {
            $now = [] === ($snapshot[$i] ?? []) ? [] : self::values($entity);
            foreach ($snapshot[$i] ?? [] as $property => $value) {
                $current = $now[$property] ?? null;
                if ($current === $value || (\is_float($current) && \is_float($value) && is_nan($current) && is_nan($value))) {
                    continue;
                }
                try {
                    self::assign($entity, $property, $value);
                } catch (\Throwable) {
                    // the entity keeps the value of the rolled back write, as before
                }
            }
        }
    }

    /** Sets a property, including a private or readonly one: used to attach the loaded relations. */
    public static function assign(object $entity, string $property, mixed $value): void
    {
        self::accessors($entity::class)[0]($entity, $property, $value);
    }

    /**
     * A collection with the values of a property as its keys.
     *
     * @param list<object> $collection
     *
     * @return array<int|string, object>
     */
    public static function indexed(array $collection, string $index, string $owner, string $property): array
    {
        $indexed = [];
        foreach ($collection as $child) {
            $key = $child;
            foreach (explode('.', $index) as $step) { // a property of a value object
                $key = \is_object($key) ? self::read($key, $step) : null;
            }
            $key = $key instanceof \BackedEnum ? $key->value : $key;
            if (!\is_int($key) && !\is_string($key)) {
                throw new LogicException("{$owner}::\${$property} is indexed by \${$index}, which holds no int or string");
            }
            if (isset($indexed[$key])) {
                throw new LogicException(\sprintf('%s::$%s is indexed by $%s, and two of its entities have the key %s: make it unique for each %s', $owner, $property, $index, var_export($key, true), $owner));
            }
            $indexed[$key] = $child;
        }

        return $indexed;
    }

    /**
     * Notes that the null of a relation may stand for an entity hidden by a filter or the tenant: the writes then leave its
     * foreign key as it is, as they do for a relation that is not loaded.
     */
    public static function hide(object $entity, string $property): void
    {
        self::$hidden ??= new \WeakMap();
        self::$hidden[$entity] = [$property => true] + (self::$hidden[$entity] ?? []);
    }

    /** Whether the null of a relation was noted by hide(). */
    public static function hides(object $entity, string $property, mixed $value): bool
    {
        return null === $value && isset(self::$hidden[$entity][$property]);
    }

    /** Forgets the notes of hide() on the relations that the application gave, once they are written. */
    public static function written(object $entity): void
    {
        if (isset(self::$hidden[$entity])) {
            $values = self::values($entity);
            self::$hidden[$entity] = array_filter(self::$hidden[$entity], static fn (string $property) => !isset($values[$property]), \ARRAY_FILTER_USE_KEY);
        }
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
     *
     * @return list<mixed>
     */
    public static function project(iterable $rows, array $plan, array $slots, Dialect $dialect): array
    {
        $out = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $key => $arg) {
                if ('k' === $arg[0]) {
                    throw new LogicException('The key of a group is a column of its plan');
                }
                if ('v' === $arg[0]) {
                    $values[$key] = $slots[$arg[1]];
                    continue;
                }
                if ('o' === $arg[0]) {
                    $values[$key] = self::object($arg[2], $arg[3], $dialect)($row, $arg[1], $arg[4]);
                    continue;
                }
                $value = $row[$arg[1]];
                // a property selected as is keeps its PHP type, a computed column stays as the database returns it
                $values[$key] = null === $arg[2] ? $value : Converter::fromDb($value, $arg[2]);
            }
            $out[] = match ($plan['shape']) {
                'new' => new ($plan['class'] ?? throw new LogicException('A projection into an object has no class'))(...$values),
                'array' => $values,
                default => $values[0],
            };
        }

        return $out;
    }

    /**
     * The primary key of a row as reference() takes it, from its columns.
     *
     * @param class-string                     $class
     * @param list<int|float|string|bool|null> $row
     *
     * @return string|array<mixed>
     */
    public static function id(string $class, array $row, int &$i): string|array
    {
        $meta = Metadata::for($class);
        $id = [];
        foreach ($meta->keys as $property) {
            $id[$property] = isset($meta->relations[$property]) ? self::id($meta->relations[$property]['target'], $row, $i) : (string) $row[$i++];
        }

        return 1 === \count($id) ? $id[$meta->keys[0]] : $id;
    }

    /** The index of the first column of a value object among the fields of its entity. */
    private static function position(Metadata $meta, string $path): int
    {
        return (int) array_find_key(array_keys($meta->fields), static fn (string $field) => str_starts_with($field, $path.'.'));
    }

    /**
     * Creates a value object from its columns in a row, which start at the given index. It is null when its required
     * columns are, if it can be: from its type, or because the entity that holds it may be missing.
     *
     * @param class-string $entity
     *
     * @return \Closure(list<int|float|string|bool|null>, int, bool=): ?object
     */
    private static function object(string $entity, string $path, Dialect $dialect): \Closure
    {
        return self::$objects["{$dialect->driver()} $entity.$path"] ??= self::buildObject(Metadata::for($entity), $path, $dialect);
    }

    /** @return \Closure(list<int|float|string|bool|null>, int, bool=): ?object */
    private static function buildObject(Metadata $meta, string $path, Dialect $dialect): \Closure
    {
        ['class' => $class, 'nullable' => $nullable, 'properties' => $properties, 'required' => $required] = $meta->objects[$path];
        $r = new \ReflectionClass($class);
        $fields = array_flip(array_keys(Metadata::under($path, $meta->fields)));
        $required = array_map(static fn (string $field) => $fields[substr($field, \strlen($path) + 1)], $required) ?: array_values($fields);
        $values = $objects = [];
        foreach ($properties as $property) {
            isset($fields[$property])
                ? $values[$property] = [$fields[$property], $dialect->type($meta->fields["$path.$property"]['type'], $meta->fields["$path.$property"]['sqlType'])]
                : $objects[$property] = [self::position($meta, "$path.$property") - self::position($meta, $path), self::object($meta->class, "$path.$property", $dialect)];
        }
        $hooks = [] !== self::hooked($class);
        $hydrate = static function (array $row, int $start, bool $missing = false) use ($r, $nullable, $required, $values, $objects, $class, $hooks): ?object {
            /** @var list<int|float|string|bool|null> $row a row fetched by Database::fetchAll() */
            $nulls = 0;
            if ($nullable || $missing) {
                foreach ($required as $i) {
                    $nulls += (int) (null === $row[$start + $i]);
                }
                if ($nulls === \count($required)) {
                    return null;
                }
                if ($nullable && 0 < $nulls) {
                    throw new MappingException("a part of the $class is missing: the columns of its required properties must all be null, or none");
                }
            }
            $object = $r->newInstanceWithoutConstructor();
            foreach ($values as $property => [$i, $type]) {
                $value = Converter::fromDb($row[$start + $i], $type);
                $hooks ? Hydrator::assign($object, $property, $value) : $object->$property = $value;
            }
            foreach ($objects as $property => [$i, $build]) {
                $hooks ? Hydrator::assign($object, $property, $build($row, $start + $i)) : $object->$property = $build($row, $start + $i);
            }

            return $object;
        };

        // in the scope of the value object: its properties can be private or readonly
        return \Closure::bind($hydrate, null, $class);
    }

    private static function build(Metadata $meta, Dialect $dialect): \Closure
    {
        $r = new \ReflectionClass($meta->class);
        $names = array_keys($meta->fields);
        $types = array_map(static fn (array $field) => $dialect->type($field['type'], $field['sqlType']), array_values($meta->fields));
        $hooked = array_intersect_key(self::hooked($meta->class), $meta->fields);
        $props = array_filter(array_diff($names, array_keys($hooked)), static fn (string $name) => !str_contains($name, '.'));
        $hooked = array_combine(array_map(static fn (string $name) => (int) array_search($name, $names, true), array_keys($hooked)), $hooked);
        $objects = [];
        foreach (array_keys($meta->objects) as $property) {
            if (!str_contains($property, '.')) {
                $objects[$property] = [self::position($meta, $property), self::object($meta->class, $property, $dialect)];
            }
        }
        // the relations of the primary key, whose columns come after the fields
        $keys = [];
        $next = \count($names);
        foreach (array_diff($meta->keys, $names) as $property) {
            $keys[$property] = [$next, $meta->relation($property)['target']];
            $next += \count($meta->columns($property));
        }

        // a relation that is not loaded is uninitialized, even with a default value: update() would write the null of `?User $user = null`
        $defaults = array_values(array_filter(array_keys($meta->relations), static fn (string $name) => $r->getProperty($name)->hasDefaultValue()));
        foreach ($defaults as $property) {
            if ($r->getProperty($property)->hasHooks()) {
                throw new MappingException("{$r->name}::\${$property} is a relation with hooks: it cannot have a default value"); // PHP cannot unset it
            }
        }

        $hydrate = static function (array $row) use ($r, $props, $types, $hooked, $objects, $keys, $defaults): object {
            /** @var list<int|float|string|bool|null> $row a row fetched by Database::fetchAll() */
            $entity = $r->newInstanceWithoutConstructor();
            foreach ($defaults as $prop) {
                unset($entity->$prop);
            }
            $prop = '';
            try {
                foreach ($props as $i => $prop) {
                    $entity->$prop = Converter::fromDb($row[$i], $types[$i]);
                }
                foreach ($hooked as $i => $property) {
                    $prop = $property->name;
                    $property->setRawValue($entity, Converter::fromDb($row[$i], $types[$i]));
                }
                foreach ($objects as $prop => [$i, $object]) {
                    Hydrator::assign($entity, $prop, $object($row, $i)); // self is the entity here
                }
                foreach ($keys as $prop => [$i, $target]) {
                    $entity->$prop = Hydrator::reference($target, Hydrator::id($target, $row, $i));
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
