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
 * @phpstan-type Field array{column: string, type: string, nullable: bool}
 * @phpstan-type ManyToOneRelation array{kind: 'many-to-one', target: class-string, column: string, nullable: bool}
 * @phpstan-type OneToManyRelation array{kind: 'one-to-many', target: class-string, mappedBy: string}
 * @phpstan-type OneToOneRelation array{kind: 'one-to-one', target: class-string, mappedBy: string, nullable: true}
 * @phpstan-type ManyToManyRelation array{kind: 'many-to-many', target: class-string, table: string, column: string, targetColumn: string}
 * @phpstan-type Relation ManyToOneRelation|OneToManyRelation|OneToOneRelation|ManyToManyRelation
 *
 * @internal
 */
final class Metadata
{
    /** @var array<class-string, self> immutable and bounded by the number of classes: safe in worker mode */
    private static array $cache = [];

    /** The property of a primary key that other entities can refer to: a single column, not itself a relation. */
    public string $id {
        get => 1 === \count($this->keys) && isset($this->fields[$this->keys[0]])
            ? $this->keys[0]
            : throw new MappingException("The primary key of {$this->class} is composite, or a relation: no relation can refer to it");
    }
    /** @var list<string> the properties read by a query: the fields, then the relations of the primary key */
    public readonly array $loaded;

    /**
     * @param class-string            $class
     * @param array<string, Field>    $fields    property => column, in declaration order
     * @param array<string, Relation> $relations
     * @param non-empty-list<string>  $keys      properties of the primary key: fields or many-to-one relations
     * @param string|null             $version   property of the version, checked on write
     * @param list<string>            $generated properties computed by the database
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
        public readonly array $relations,
        public readonly array $keys,
        public readonly ?string $version,
        public readonly array $generated,
    ) {
        $this->loaded = [...array_keys($fields), ...array_values(array_diff($keys, array_keys($fields)))];
    }

    /** @param class-string $class */
    public static function for(string $class): self
    {
        return self::$cache[$class] ??= self::load($class);
    }

    /** @return Field */
    public function field(string $property): array
    {
        return $this->fields[$property] ?? throw new MappingException("Unmapped property: {$this->class}::\${$property}");
    }

    /** @return Relation */
    public function relation(string $property): array
    {
        return $this->relations[$property] ?? throw new MappingException("{$this->class}::\${$property} is not a relation");
    }

    public function idColumn(): string
    {
        return $this->fields[$this->id]['column'];
    }

    /** The column of a field or of a many-to-one relation. */
    public function column(string $property): string
    {
        return $this->fields[$property]['column'] ?? $this->mappedColumn($property);
    }

    /** @return non-empty-list<string> */
    public function keyColumns(): array
    {
        return array_map($this->column(...), $this->keys);
    }

    /** The column of the many-to-one relation that the other side of a relation names with #[ReferencedBy]. */
    public function mappedColumn(string $property): string
    {
        $relation = $this->relation($property);

        return 'many-to-one' === $relation['kind'] ? $relation['column'] : throw new MappingException("{$this->class}::\${$property} must be typed with an entity: #[ReferencedBy] names the property holding the foreign key");
    }

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $entity = ($r->getAttributes(Entity::class)[0] ?? null)?->newInstance()
            ?? throw new MappingException("$class has no #[Entity] attribute");

        $fields = $relations = $generated = [];
        $keys = [];
        $version = null;
        foreach ($r->getProperties() as $p) {
            if ($p->isStatic() || $p->isVirtual()) {
                continue; // a virtual property holds no value: its hooks compute it
            }
            $type = $p->getType();
            if (!$type instanceof \ReflectionNamedType) {
                throw new MappingException("{$class}::\${$p->name} must have a single named type");
            }
            // before PHP 8.5, reflection does not resolve self
            $typeName = 'self' === $type->getName() ? $p->getDeclaringClass()->name : $type->getName();
            $referencedBy = ($p->getAttributes(ReferencedBy::class)[0] ?? null)?->newInstance();
            $linkedBy = ($p->getAttributes(LinkedBy::class)[0] ?? null)?->newInstance();
            $foreignKey = ($p->getAttributes(ForeignKey::class)[0] ?? null)?->newInstance();
            if (null !== $linkedBy) {
                if ('array' !== $typeName) {
                    throw new MappingException("{$class}::\${$p->name} must be an array to hold the linked entities");
                }
                $column = $linkedBy->column ?? self::snake($r->getShortName()).'_id';
                $targetColumn = $linkedBy->targetColumn ?? self::snake(new \ReflectionClass($linkedBy->entity)->getShortName()).'_id';
                if ($column === $targetColumn) {
                    throw new MappingException("{$class}::\${$p->name} links two entities with the same column: set column and targetColumn");
                }
                $relations[$p->name] = ['kind' => 'many-to-many', 'target' => $linkedBy->entity, 'table' => $linkedBy->table, 'column' => $column, 'targetColumn' => $targetColumn];
            } elseif (null !== $referencedBy) {
                $relations[$p->name] = match (true) {
                    'array' === $typeName => ['kind' => 'one-to-many', 'target' => $referencedBy->entity, 'mappedBy' => $referencedBy->property],
                    $typeName === $referencedBy->entity && $type->allowsNull() => ['kind' => 'one-to-one', 'target' => $referencedBy->entity, 'mappedBy' => $referencedBy->property, 'nullable' => true],
                    default => throw new MappingException("{$class}::\${$p->name} must be an array, or ?{$referencedBy->entity} when a single one refers to this entity"),
                };
            } elseif (null !== $foreignKey || self::isEntity($typeName)) {
                if (!self::isEntity($typeName)) {
                    throw new MappingException("{$class}::\${$p->name} must be typed with an entity to hold a foreign key");
                }
                $relations[$p->name] = ['kind' => 'many-to-one', 'target' => $typeName, 'column' => $foreignKey->column ?? self::snake($p->name).'_id', 'nullable' => $type->allowsNull()];
            } else {
                if (!Converter::supports($typeName, ($p->getAttributes(ValueObject::class)[0] ?? null)?->newInstance())) {
                    throw new MappingException("{$class}::\${$p->name}: a $typeName cannot be stored in a column. Add #[ValueObject] to the property, or to its class");
                }
                $column = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance();
                $fields[$p->name] = [
                    'column' => $column->name ?? self::snake($p->name),
                    'type' => $typeName,
                    'nullable' => $type->allowsNull(),
                ];
                if ([] !== $p->getAttributes(Generated::class)) {
                    $generated[] = $p->name;
                }
                if ([] !== $p->getAttributes(Version::class)) {
                    $version = 'int' === $typeName && !$type->allowsNull() ? $p->name : throw new MappingException("{$class}::\${$p->name} must be an int to hold a version");
                }
            }
            if ([] !== $p->getAttributes(PrimaryKey::class)) {
                if ($type->allowsNull() || 'many-to-one' !== ($relations[$p->name]['kind'] ?? 'many-to-one')) {
                    throw new MappingException("{$class}::\${$p->name} cannot be in a primary key: it can be null, or is not a column");
                }
                $keys[] = $p->name;
            }
        }
        if ([] === $keys) {
            $keys = isset($fields['id']) ? ['id'] : throw new MappingException("$class has no primary key: add an \$id property or mark one with #[PrimaryKey]");
        }

        return new self($class, $entity->table ?? self::snake($r->getShortName()), $fields, $relations, $keys, $version, $generated);
    }

    /** @phpstan-assert-if-true class-string $class */
    private static function isEntity(string $class): bool
    {
        return class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class);
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
