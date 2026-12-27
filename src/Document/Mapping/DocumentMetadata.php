<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Check;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\NotMapped;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use Eyrie\Mapping\Version;
use MongoDB\BSON\ObjectId;

/**
 * How a class with #[Document] is stored.
 *
 * @phpstan-type DocumentIndex array{properties: non-empty-list<string>, fields: non-empty-list<string>, optional: list<string>, unique: bool}
 * @phpstan-type Collection array{target: class-string, mappedBy: string, single: bool, orderBy: array<string, bool>, indexBy: ?string}
 *
 * @internal
 */
final class DocumentMetadata
{
    // bounded by the number of classes: safe in worker mode
    /** @var array<class-string, self> */
    private static array $cache = [];
    /** @var array<class-string, array<string, Field>> */
    private static array $embedded = [];
    /** @var array<string, bool> whether an object of a class is embedded */
    private static array $embeds = [];

    /** Attributes about SQL. */
    private const array REFUSED = [Column::class => '#[StoredAs] gives the name of a field', Generated::class => 'MongoDB computes no value', ForeignKey::class => 'a property typed with a document stores its key', LinkedBy::class => 'use #[ListOf] with the class of the documents', Check::class => 'MongoDB has no equivalent'];
    /** Attributes of the properties of a document, that an embedded object cannot have. */
    private const array OF_DOCUMENT = [PrimaryKey::class, Version::class, Index::class, Unique::class, ReferencedBy::class, SoftDelete::class, Tenant::class];

    /**
     * @param class-string              $class
     * @param array<string, Field>      $fields     by property, the key included
     * @param Field                     $key        stored in `_id`
     * @param array<string, Collection> $referenced the properties with #[ReferencedBy]
     * @param list<DocumentIndex>       $indexes    the ones of #[Index] and #[Unique]
     */
    private function __construct(
        public readonly string $class,
        public readonly string $collection,
        public readonly array $fields,
        public readonly Field $key,
        public readonly array $referenced,
        public readonly ?string $version,
        public readonly ?string $softDelete,
        public readonly ?string $tenant,
        public readonly array $indexes,
    ) {
    }

    /** @param class-string $class */
    public static function for(string $class): self
    {
        return self::$cache[$class] ??= self::load($class);
    }

    public static function isDocument(string $class): bool
    {
        return class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Document::class);
    }

    /**
     * The fields of an embedded object, by property.
     *
     * @param class-string $class
     *
     * @return array<string, Field>
     */
    public static function embedded(string $class): array
    {
        if (isset(self::$embedded[$class])) {
            return self::$embedded[$class];
        }
        $fields = [];
        foreach (new \ReflectionClass($class)->getProperties() as $property) {
            if (self::isIgnored($property)) {
                continue;
            }
            foreach (self::OF_DOCUMENT as $attribute) {
                if ([] !== $property->getAttributes($attribute)) {
                    throw new MappingException(\sprintf('%s::$%s: #[%s] is for the property of a document, not of an embedded object', $class, $property->name, new \ReflectionClass($attribute)->getShortName()));
                }
            }
            $field = self::field($property);
            if (FieldType::REFERENCE === $field->type->kind || FieldType::REFERENCE === $field->type->element?->kind) {
                throw new MappingException("{$class}::\${$property->name}: an embedded object cannot hold a document. Keep the reference in the document, or store its key");
            }
            $fields[$property->name] = $field;
        }

        return self::$embedded[$class] = self::checked($class, $fields);
    }

    /**
     * Whether an object of this class is embedded: its own attribute tells it, or the one of a property.
     *
     * @param class-string $class
     */
    public static function isEmbedded(string $class): bool
    {
        return self::$embeds[$class] ??= self::isObject((new \ReflectionClass($class)->getAttributes(ValueObject::class)[0] ?? null)?->newInstance());
    }

    private static function isObject(?ValueObject $definition): bool
    {
        return null !== $definition && null === $definition->from && null === $definition->to;
    }

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $document = ($r->getAttributes(Document::class)[0] ?? null)?->newInstance() ?? throw new MappingException("$class has no #[Document] attribute");
        if ([] !== $r->getAttributes(Entity::class)) {
            throw new MappingException("$class has #[Entity] and #[Document]: a class is stored in one kind of database");
        }
        $fields = $referenced = $special = [];
        $key = null;
        foreach ($r->getProperties() as $p) {
            if (self::isIgnored($p)) {
                continue;
            }
            $name = "{$class}::\${$p->name}";
            $referencedBy = ($p->getAttributes(ReferencedBy::class)[0] ?? null)?->newInstance();
            if (null !== $referencedBy) {
                $referenced[$p->name] = self::referenced($p, $referencedBy, $name);
                continue;
            }
            $isKey = [] !== $p->getAttributes(PrimaryKey::class);
            $field = self::field($p, $isKey);
            foreach ([Version::class, SoftDelete::class, Tenant::class] as $attribute) {
                if ([] !== $p->getAttributes($attribute)) {
                    isset($special[$attribute]) && throw new MappingException("$class has two #[".new \ReflectionClass($attribute)->getShortName().']');
                    $special[$attribute] = $p->name;
                }
            }
            if ($isKey) {
                null === $key || throw new MappingException("$class has two #[PrimaryKey]: the key of a document is a single field");
                $key = $field;
            }
            $fields[$p->name] = $field;
        }
        if (null === $key) {
            $id = $r->hasProperty('id') && isset($fields['id']) ? $r->getProperty('id') : throw new MappingException("$class has no key: add an \$id property, or mark one with #[PrimaryKey]");
            $key = $fields['id'] = self::field($id, true);
        }
        if (FieldType::VALUE !== $key->type->kind || $key->type->nullable || \in_array($key->type->class, ['array', 'mixed'], true)) {
            throw new MappingException("{$class}::\${$key->property} cannot be the key of a document: it must be a single value that is never null");
        }
        $type = static fn (string $attribute): ?FieldType => isset($special[$attribute]) ? $fields[$special[$attribute]]->type : null;
        $name = static fn (string $attribute): string => $special[$attribute] ?? '';
        $version = $type(Version::class);
        if (null !== $version && ('int' !== $version->class || $version->nullable)) {
            throw new MappingException("{$class}::\${$name(Version::class)} must be an int to hold a version");
        }
        $softDelete = $type(SoftDelete::class);
        if (null !== $softDelete && (\DateTimeImmutable::class !== $softDelete->class || !$softDelete->nullable)) {
            throw new MappingException("{$class}::\${$name(SoftDelete::class)} must be a ?DateTimeImmutable to hold the date of deletion");
        }
        if (!\in_array($type(Tenant::class)?->kind, [null, FieldType::VALUE, FieldType::REFERENCE], true)) {
            throw new MappingException("{$class}::\${$name(Tenant::class)} must be a value or a document to hold the tenant");
        }

        return new self($class, $document->collection ?? self::snake($r->getShortName()), self::checked($class, $fields), $key, $referenced, $special[Version::class] ?? null, $special[SoftDelete::class] ?? null, $special[Tenant::class] ?? null, self::indexes($r, $fields));
    }

    /**
     * What include() loads for a property: another document, or several.
     *
     * @return array{target: class-string, many: bool, by: Collection|null} `by` is the one of #[ReferencedBy]
     */
    public function relation(string $property): array
    {
        $by = $this->referenced[$property] ?? null;
        if (null !== $by) {
            return ['target' => $by['target'], 'many' => !$by['single'], 'by' => $by];
        }
        $type = $this->fields[$property]->type ?? throw new LogicException("{$this->class}::\${$property} is not a stored property");
        $reference = $type->element ?? $type;

        return FieldType::REFERENCE === $reference->kind
            ? ['target' => $reference->className(), 'many' => null !== $type->element, 'by' => null]
            : throw new LogicException("{$this->class}::\${$property} is not a reference to a document: it is always loaded");
    }

    /** The field of a property, or of a path such as `shipping.city`. */
    public function path(string $path): string
    {
        return self::stored($this->class, explode('.', $path), $this->fields)[0];
    }

    /**
     * The properties that a write gives to a document.
     *
     * @param class-string $class
     *
     * @return list<string|null>
     */
    public static function written(string $class): array
    {
        $meta = self::for($class);

        return [$meta->version, $meta->softDelete];
    }

    /**
     * @param \ReflectionClass<object> $r
     * @param array<string, Field>     $fields
     *
     * @return list<DocumentIndex>
     */
    private static function indexes(\ReflectionClass $r, array $fields): array
    {
        $indexes = [];
        foreach ([$r, ...$r->getProperties()] as $holder) {
            foreach ([Index::class, Unique::class] as $attribute) {
                foreach ($holder->getAttributes($attribute) as $definition) {
                    $name = $r->name.($holder instanceof \ReflectionProperty ? "::\${$holder->name}" : '');
                    $index = $definition->newInstance();
                    if (null !== $index->where || null !== $index->using || null !== $index->expression) {
                        throw new MappingException("$name: the options of an index are written in SQL, and a document has none: create this index with the tools of MongoDB");
                    }
                    $properties = $holder instanceof \ReflectionProperty ? [$holder->name] : $index->properties;
                    if ([] === $properties) {
                        throw new MappingException("$name: an index on a document gives its properties, such as #[Index('customer', 'createdAt')]");
                    }
                    $stored = array_map(static fn (string $path) => self::stored($name, explode('.', $path), $fields), $properties);
                    $indexes[] = ['properties' => $properties, 'fields' => array_column($stored, 0), 'optional' => array_column(array_filter($stored, static fn (array $field) => $field[1]), 0), 'unique' => Unique::class === $attribute];
                }
            }
        }

        return $indexes;
    }

    /**
     * The field of a path of properties, which goes through embedded objects and lists: `lines.sku`.
     *
     * @param list<string>         $path
     * @param array<string, Field> $fields
     *
     * @return array{string, bool} its name, and whether a document can have no value there
     */
    private static function stored(string $name, array $path, array $fields): array
    {
        $field = $fields[$path[0] ?? ''] ?? throw new MappingException("$name: \${$path[0]} is not a stored property");
        if (1 === \count($path)) {
            return [$field->stored, $field->type->nullable];
        }
        $type = $field->type->element ?? $field->type;
        [$stored, $isOptional] = FieldType::OBJECT === $type->kind
            ? self::stored($name, \array_slice($path, 1), self::embedded($type->className()))
            : throw new MappingException("$name: \${$path[0]} is not an embedded object, nor a list of them");

        return [$field->stored.'.'.$stored, $isOptional || $field->type->nullable];
    }

    /**
     * @param array<string, Field> $fields
     *
     * @return array<string, Field>
     */
    private static function checked(string $class, array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            if (isset($names[$field->stored])) {
                throw new MappingException("Two properties of $class are stored in the field \"{$field->stored}\"");
            }
            $names[$field->stored] = true;
        }

        return [] !== $fields ? $fields : throw new MappingException("$class has no property to store");
    }

    /** @return Collection */
    private static function referenced(\ReflectionProperty $p, ReferencedBy $attribute, string $name): array
    {
        [$type, $class] = self::type($p);
        $isSingle = 'array' !== $class;
        if (!self::isDocument($attribute->entity)) {
            throw new MappingException("$name: {$attribute->entity} is not a document");
        }
        if ($isSingle && ($class !== $attribute->entity || !$type->allowsNull())) {
            throw new MappingException("$name must be an array, or ?{$attribute->entity} when a single one refers to this document");
        }
        if ($isSingle && ([] !== $attribute->orderBy || null !== $attribute->indexBy)) {
            throw new MappingException("$name is a single document: orderBy and indexBy are for a collection");
        }
        $order = [];
        foreach ($attribute->orderBy as $property => $direction) {
            // @phpstan-ignore function.alreadyNarrowedType, instanceof.alwaysTrue, booleanOr.alwaysFalse (the attribute does not check what the array holds)
            if (!\is_string($property) || !$direction instanceof \SortDirection) {
                throw new MappingException("$name: orderBy gives a \SortDirection to each property, such as ['position' => \SortDirection::Ascending]");
            }
            $order[$property] = \SortDirection::Descending === $direction;
        }

        return ['target' => $attribute->entity, 'mappedBy' => $attribute->property, 'single' => $isSingle, 'orderBy' => $order, 'indexBy' => $attribute->indexBy];
    }

    private static function field(\ReflectionProperty $p, bool $isKey = false): Field
    {
        $name = "{$p->class}::\${$p->name}";
        foreach (self::REFUSED as $attribute => $reason) {
            if ([] !== $p->getAttributes($attribute)) {
                throw new MappingException(\sprintf('%s: #[%s] is for an entity: %s', $name, new \ReflectionClass($attribute)->getShortName(), $reason));
            }
        }
        $stored = ($p->getAttributes(StoredAs::class)[0] ?? null)?->newInstance()->name;
        if (null !== $stored && ($isKey || '' === $stored || str_contains($stored, '.') || str_starts_with($stored, '$'))) {
            throw new MappingException($isKey ? "$name is the key: it is always stored in _id" : "$name: \"$stored\" is not the name of a field");
        }
        [$type, $class] = self::type($p);
        $list = ($p->getAttributes(ListOf::class)[0] ?? null)?->newInstance();
        if (null !== $list && 'array' !== $class) {
            throw new MappingException("$name must be an array to have #[ListOf]");
        }
        $definition = ($p->getAttributes(ValueObject::class)[0] ?? null)?->newInstance();

        return new Field($p->name, $isKey ? '_id' : $stored ?? $p->name, null === $list
            ? self::fieldType($name, $class, $type->allowsNull(), $definition)
            : new FieldType(FieldType::LIST, 'array', $type->allowsNull(), self::fieldType($name, $list->type, false, $definition)));
    }

    private static function fieldType(string $name, string $class, bool $nullable, ?ValueObject $definition): FieldType
    {
        if (self::isDocument($class)) {
            return new FieldType(FieldType::REFERENCE, $class, $nullable);
        }
        if (class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class)) {
            throw new MappingException("$name: $class is an entity, stored in another database: store its key");
        }
        $own = $definition ?? (class_exists($class) ? (new \ReflectionClass($class)->getAttributes(ValueObject::class)[0] ?? null)?->newInstance() : null);
        if (class_exists($class) && self::isObject($own)) {
            self::$embeds[$class] = true;

            return new FieldType(FieldType::OBJECT, $class, $nullable);
        }
        if (ObjectId::class !== $class && !Converter::supports($class, $definition)) {
            throw new MappingException("$name: a $class cannot be stored. Add #[ValueObject] to its class");
        }

        return new FieldType(FieldType::VALUE, $class, $nullable);
    }

    private static function isIgnored(\ReflectionProperty $p): bool
    {
        return $p->isStatic() || $p->isVirtual() || [] !== $p->getAttributes(NotMapped::class);
    }

    /** @return array{\ReflectionNamedType, string} */
    private static function type(\ReflectionProperty $p): array
    {
        $type = $p->getType();
        if (!$type instanceof \ReflectionNamedType) {
            throw new MappingException("{$p->class}::\${$p->name} must have a single named type");
        }

        return [$type, 'self' === $type->getName() ? $p->class : $type->getName()];
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
