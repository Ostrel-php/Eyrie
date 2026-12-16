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
 * The conversion of a value object.
 *
 * @internal
 */
final readonly class ValueType
{
    /**
     * @param ValueObject|null        $definition null when the class follows the convention
     * @param \Closure(mixed): object $from
     * @param \Closure(object): mixed $to
     * @param string                  $scalar     the PHP type of the stored value
     */
    private function __construct(public ?ValueObject $definition, public \Closure $from, public \Closure $to, public string $scalar)
    {
    }

    public function read(int|float|string|bool $value): object
    {
        return ($this->from)(Converter::fromDb($value, $this->scalar));
    }

    /** The conversion of a class, from its attribute or its methods, null when it has none. */
    public static function of(string $class, ?ValueObject $definition = null): ?self
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return null;
        }
        $definition ??= (new \ReflectionClass($class)->getAttributes(ValueObject::class)[0] ?? null)?->newInstance();
        if (null === $definition && (!method_exists($class, 'fromString') || !method_exists($class, '__toString'))) {
            return null;
        }
        if (null !== $definition && null === $definition->from && null === $definition->to) {
            return null; // several columns: see Metadata
        }
        $factory = $definition->from ?? 'fromString';
        $to = $definition->to ?? '__toString';
        [$owner, $method] = str_contains($factory, '::') ? explode('::', $factory, 2) : [$class, $factory];
        if (!method_exists($owner, $method) || (!method_exists($class, $to) && !property_exists($class, $to))) {
            throw new MappingException("#[ValueObject] of $class needs $factory() and $to");
        }
        $from = new \ReflectionMethod($owner, $method);
        $type = ($from->getParameters()[0] ?? null)?->getType();

        return new self(
            $definition,
            match (true) {
                $from->isConstructor() => static fn (mixed $value): object => new $class($value),
                $from->isStatic() && $from->isPublic() => static function (mixed $value) use ($owner, $method): object {
                    $object = $owner::$method($value);

                    return \is_object($object) ? $object : throw new MappingException("$owner::$method() returned no object");
                },
                default => throw new MappingException("#[ValueObject] of $class: $factory() must be public and static"),
            },
            method_exists($class, $to) ? static fn (object $value): mixed => $value->$to() : static fn (object $value): mixed => $value->$to,
            $type instanceof \ReflectionNamedType && \in_array($type->getName(), ['int', 'float', 'bool'], true) ? $type->getName() : 'string',
        );
    }
}
