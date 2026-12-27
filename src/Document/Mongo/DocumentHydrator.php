<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\Field;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Converter;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Type;
use MongoDB\BSON\UTCDateTime;

/**
 * Documents <-> objects.
 *
 * @phpstan-import-type Plan from MongoLanguage
 *
 * @internal
 */
final class DocumentHydrator
{
    /** @var array<class-string, \Closure(array<mixed>): object> bounded by the number of classes */
    private static array $builders = [];
    /** @var \WeakMap<object, array<string, list<object>>>|null see shorten() */
    private static ?\WeakMap $shortened = null;

    /**
     * An object from its document. The references are left uninitialized: include() loads them.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<mixed>    $document
     *
     * @return T
     */
    public static function document(string $class, array $document): object
    {
        $meta = DocumentMetadata::for($class);
        try {
            /** @var T $object */
            $object = (self::$builders[$class] ??= self::build($class, $meta->fields, array_keys($meta->referenced)))($document);
        } catch (MappingException|\ValueError $e) {
            $id = $document['_id'] ?? null;
            throw new MappingException(\sprintf('%s %s: %s', $class, \is_scalar($id) || $id instanceof \Stringable ? $id : '(without key)', $e->getMessage()), previous: $e);
        }

        return $object;
    }

    /**
     * The results of a projection: objects, arrays or values.
     *
     * @param list<array<string, mixed>> $rows
     * @param Plan                       $plan
     * @param list<mixed>                $slots
     *
     * @return list<mixed>
     */
    public static function project(array $rows, array $plan, array $slots): array
    {
        $types = array_map(static fn (array $argument) => 'field' !== $argument[0] || null === $argument[2] ? null : FieldType::import($argument[2]), $plan['args']);
        $results = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($plan['args'] as $name => $argument) {
                $type = $types[$name];
                try {
                    $values[$name] = match (true) {
                        'slot' === $argument[0] => $slots[$argument[1]],
                        'key' === $argument[0] => throw new LogicException('The key of a group is a field of its plan'),
                        null === $type => self::free($row[$argument[1]] ?? null),
                        default => self::read($row[$argument[1]] ?? null, $type),
                    };
                } catch (MappingException|\ValueError $e) {
                    throw new MappingException('A selected value'.('scalar' === $plan['shape'] ? '' : ', '.var_export($name, true).',')." {$e->getMessage()}", previous: $e);
                }
            }
            $results[] = match ($plan['shape']) {
                'new' => new ($plan['class'] ?? throw new LogicException('A projection into an object has no class'))(...$values),
                'array' => $values,
                default => $values[0],
            };
        }

        return $results;
    }

    /** A stored value as a property holds it. */
    public static function read(mixed $value, FieldType $type): mixed
    {
        if (null === $value) {
            return $type->nullable ? null : throw new MappingException('is missing, and cannot be null. Give the property a type that accepts null until every document has a value');
        }

        return match ($type->kind) {
            FieldType::VALUE => self::scalar($value, $type->class),
            FieldType::OBJECT => \is_array($value) ? self::embedded($type->className(), $value) : throw self::unexpected($value, 'an object'),
            FieldType::REFERENCE => self::read($value, $type->stored()),
            FieldType::LIST => self::list($value, $type->element ?? throw new LogicException('A list has a type of elements')),
        };
    }

    /** @return list<mixed> */
    private static function list(mixed $value, FieldType $element): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw self::unexpected($value, 'a list');
        }

        return array_map(static fn (mixed $item) => self::read($item, $element), $value);
    }

    /**
     * @param class-string $class
     * @param array<mixed> $document
     */
    private static function embedded(string $class, array $document): object
    {
        return (self::$builders[$class] ??= self::build($class, DocumentMetadata::embedded($class)))($document);
    }

    private static function scalar(mixed $value, string $class): mixed
    {
        return match ($class) {
            'string' => \is_string($value) ? $value : null,
            'int' => match (true) {
                \is_int($value) => $value,
                \is_float($value) && $value === floor($value) => (int) $value, // the shell of MongoDB writes every number as a double
                default => null,
            },
            'float' => \is_int($value) || \is_float($value) ? (float) $value : null,
            Converter::NUMBER => \is_int($value) || \is_float($value) ? $value : null,
            'bool' => \is_bool($value) ? $value : null,
            'array' => \is_array($value) ? self::free($value) : null,
            'mixed' => self::free($value),
            ObjectId::class => $value instanceof ObjectId ? $value : null,
            default => match (true) {
                is_a($class, \DateTimeInterface::class, true) => $value instanceof UTCDateTime ? self::date($value, $class) : null,
                is_subclass_of($class, \BackedEnum::class) => \is_int($value) || \is_string($value) ? $class::from($value) : null,
                \is_scalar($value) => Converter::valueType($class)?->read($value),
                default => null,
            },
        } ?? throw self::unexpected($value, 'a value of the type '.$class);
    }

    private static function date(UTCDateTime $value, string $class): \DateTimeInterface
    {
        $date = $value->toDateTimeImmutable()->setTimezone(Converter::zone());

        return \in_array($class, [\DateTimeImmutable::class, \DateTimeInterface::class], true) || !is_a($class, \DateTime::class, true) && !is_a($class, \DateTimeImmutable::class, true)
            ? $date
            : $class::createFromInterface($date);
    }

    /** Free data: only the dates are converted. */
    private static function free(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::free(...), $value),
            $value instanceof UTCDateTime => self::date($value, \DateTimeImmutable::class),
            default => $value,
        };
    }

    private static function unexpected(mixed $value, string $expected): MappingException
    {
        return new MappingException(\sprintf('holds %s instead of %s', get_debug_type($value), $expected));
    }

    /**
     * @param class-string         $class
     * @param array<string, Field> $fields
     * @param list<string>         $referenced the other properties that include() loads
     *
     * @return \Closure(array<mixed>): object
     */
    private static function build(string $class, array $fields, array $referenced = []): \Closure
    {
        $r = new \ReflectionClass($class);
        $unloaded = [...$referenced, ...array_keys(array_filter($fields, static fn (Field $field) => FieldType::REFERENCE === ($field->type->element ?? $field->type)->kind))];
        $fields = array_diff_key($fields, array_flip($unloaded));
        // uninitialized, even with a default value: update() would write the null of `?Customer $customer = null`
        $defaults = array_filter($unloaded, static fn (string $name) => $r->getProperty($name)->hasDefaultValue());
        foreach ($defaults as $property) {
            if ($r->getProperty($property)->hasHooks()) {
                throw new MappingException("{$class}::\${$property} is a reference with hooks: it cannot have a default value");
            }
        }
        $hooked = array_filter($fields, static fn (Field $field) => $r->getProperty($field->property)->hasHooks());
        $hydrate = static function (array $document) use ($r, $fields, $defaults, $hooked): object {
            $object = $r->newInstanceWithoutConstructor();
            foreach ($defaults as $property) {
                unset($object->$property);
            }
            foreach ($fields as $property => $field) {
                try {
                    $value = DocumentHydrator::read($document[$field->stored] ?? null, $field->type);
                } catch (MappingException|\ValueError $e) {
                    throw new MappingException(\sprintf('the field "%s" of %s %s', $field->stored, $r->name, $e->getMessage()), previous: $e);
                }
                isset($hooked[$property]) ? Hydrator::assign($object, $property, $value) : $object->$property = $value;
            }

            return $object;
        };

        // in the scope of the class: its properties can be private or readonly
        return \Closure::bind($hydrate, null, $class);
    }

    /**
     * A document of which only the key is known: reading another property throws.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function reference(string $class, mixed $id): object
    {
        $key = DocumentMetadata::for($class)->key;
        $reference = new \ReflectionClass($class)->newLazyGhost(
            static fn (): never => throw new LogicException(\sprintf('This %s is a reference: only its key is known, load it to read the rest', $class)),
            \ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE,
        );
        new \ReflectionProperty($class, $key->property)->setRawValueWithoutLazyInitialization($reference, \is_object($id) ? $id : self::read($id, $key->type));

        return $reference;
    }

    /** The key of a document as it is stored. */
    public static function key(object $document): mixed
    {
        $key = DocumentMetadata::for($document::class)->key;

        return self::write(Hydrator::read($document, $key->property) ?? throw new LogicException(\sprintf('This %s has no key yet: insert it first', $document::class)), $key->type);
    }

    /**
     * Notes that a list of references was loaded without the documents that a query cannot read: a write must not remove them.
     *
     * @param list<object> $list
     */
    public static function shorten(object $document, string $property, array $list): void
    {
        self::$shortened ??= new \WeakMap();
        self::$shortened[$document] = [$property => $list] + (self::$shortened[$document] ?? []);
    }

    /** Whether a value is a list noted by shorten(), which the application did not change. */
    private static function isShortened(object $document, string $property, mixed $value): bool
    {
        $loaded = self::$shortened[$document][$property] ?? null;
        if (null === $loaded || null === $value) {
            return false;
        }

        return $loaded === $value ?: throw new LogicException($document::class."::\${$property} was loaded without some of its documents, which were deleted or that the query cannot read: change this list with DocumentQuery::update()");
    }

    /**
     * The fields of an object as they are stored, without the properties that are not initialized.
     *
     * @param array<string, Field> $fields
     *
     * @return array<string, mixed>
     */
    public static function row(object $object, array $fields): array
    {
        $row = [];
        foreach (Hydrator::values($object) as $property => $value) {
            if (isset($fields[$property]) && !Hydrator::hides($object, $property, $value) && !self::isShortened($object, $property, $value)) {
                try {
                    $row[$fields[$property]->stored] = self::write($value, $fields[$property]->type);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException($object::class."::\${$property}: {$e->getMessage()}", previous: $e);
                }
            }
        }

        return $row;
    }

    /** The value of a property as it is stored. */
    public static function write(mixed $value, FieldType $type): mixed
    {
        if (null === $value) {
            return $type->nullable ? null : throw new InvalidArgumentException('a null cannot be stored here');
        }

        return match ($type->kind) {
            FieldType::VALUE => self::checked($value, $type->class),
            FieldType::LIST => \is_array($value)
                ? array_values(array_map(static fn (mixed $item) => self::write($item, $type->element ?? throw new LogicException('A list has a type of elements')), $value))
                : throw self::refused($value, 'a list'),
            default => $value instanceof $type->class ? self::value($value) : throw self::refused($value, $type->class),
        };
    }

    private static function checked(mixed $value, string $class): mixed
    {
        return match ($class) {
            'int' => \is_int($value) ? $value : throw self::refused($value, $class),
            'float' => \is_int($value) || \is_float($value) ? (float) $value : throw self::refused($value, $class),
            'string' => \is_string($value) ? $value : throw self::refused($value, $class),
            'bool' => \is_bool($value) ? $value : throw self::refused($value, $class),
            'array', 'mixed' => self::value($value),
            default => $value instanceof $class ? self::value($value) : throw self::refused($value, $class),
        };
    }

    private static function refused(mixed $value, string $expected): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('%s expected, %s given', $expected, get_debug_type($value)));
    }

    /** Any value as MongoDB stores it, such as one that a query captures. */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            null === $value, \is_scalar($value) => $value,
            \is_array($value) => array_map(self::value(...), $value),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => new UTCDateTime($value),
            $value instanceof Type => $value,
            !\is_object($value) => throw self::refused($value, 'a value'),
            DocumentMetadata::isDocument($value::class) => self::key($value),
            DocumentMetadata::isEmbedded($value::class) => self::object($value),
            null !== $type = Converter::valueType($value::class) => self::value(($type->to)($value)),
            default => throw self::refused($value, 'a value that can be stored'),
        };
    }

    /** An embedded object: a cast, as an array without any field would be stored as a list. */
    private static function object(object $value): object
    {
        return (object) self::complete($value, DocumentMetadata::embedded($value::class));
    }

    /**
     * A new object as it is stored: a null is not written, and each other property needs a value.
     *
     * @param array<string, Field> $fields
     *
     * @return array<string, mixed>
     */
    public static function complete(object $object, array $fields): array
    {
        $row = self::row($object, $fields);
        foreach ($fields as $property => $field) {
            if (!$field->type->nullable && !isset($row[$field->stored])) {
                throw new InvalidArgumentException($object::class."::\${$property} is not initialized");
            }
        }

        return array_filter($row, static fn (mixed $value) => null !== $value);
    }
}
