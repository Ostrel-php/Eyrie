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

    /**
     * @param class-string            $class
     * @param array<string, Field>    $fields    property => column, in declaration order
     * @param array<string, Relation> $relations
     * @param string                  $id        property of the primary key
     * @param string|null             $version   property of the version, checked on write
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
        public readonly array $relations,
        public readonly string $id,
        public readonly ?string $version,
    ) {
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

    /** The column of the many-to-one relation that the other side of a relation names with `mappedBy`. */
    public function mappedColumn(string $property): string
    {
        $relation = $this->relation($property);

        return 'many-to-one' === $relation['kind'] ? $relation['column'] : throw new MappingException("{$this->class}::\${$property} must be a many-to-one relation");
    }

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $entity = ($r->getAttributes(Entity::class)[0] ?? null)?->newInstance()
            ?? throw new MappingException("$class has no #[Entity] attribute");

        $fields = $relations = [];
        $id = $version = null;
        foreach ($r->getProperties() as $p) {
            if ($p->isStatic()) {
                continue;
            }
            $type = $p->getType();
            if (!$type instanceof \ReflectionNamedType) {
                throw new MappingException("{$class}::\${$p->name} must have a single named type");
            }
            // before PHP 8.5, reflection does not resolve self
            $typeName = 'self' === $type->getName() ? $p->getDeclaringClass()->name : $type->getName();
            $oneToMany = ($p->getAttributes(OneToMany::class)[0] ?? null)?->newInstance();
            $manyToMany = ($p->getAttributes(ManyToMany::class)[0] ?? null)?->newInstance();
            $oneToOne = ($p->getAttributes(OneToOne::class)[0] ?? null)?->newInstance();
            $manyToOne = ($p->getAttributes(ManyToOne::class)[0] ?? null)?->newInstance();
            if ((null !== $oneToMany || null !== $manyToMany) && 'array' !== $typeName) {
                throw new MappingException("{$class}::\${$p->name} must be an array to hold a collection");
            }
            if (null !== $manyToMany) {
                $column = $manyToMany->column ?? self::snake($r->getShortName()).'_id';
                $targetColumn = $manyToMany->targetColumn ?? self::snake(new \ReflectionClass($manyToMany->target)->getShortName()).'_id';
                if ($column === $targetColumn) {
                    throw new MappingException("{$class}::\${$p->name} links two entities with the same column: set column and targetColumn");
                }
                $relations[$p->name] = ['kind' => 'many-to-many', 'target' => $manyToMany->target, 'table' => $manyToMany->table, 'column' => $column, 'targetColumn' => $targetColumn];
            } elseif (null !== $oneToOne) {
                if (!self::isEntity($typeName) || !$type->allowsNull()) {
                    throw new MappingException("{$class}::\${$p->name} must be typed with a nullable entity: the other side of a one-to-one relation may not exist");
                }
                $relations[$p->name] = ['kind' => 'one-to-one', 'target' => $typeName, 'mappedBy' => $oneToOne->mappedBy, 'nullable' => true];
            } elseif (null !== $oneToMany) {
                $relations[$p->name] = ['kind' => 'one-to-many', 'target' => $oneToMany->target, 'mappedBy' => $oneToMany->mappedBy];
            } elseif (null !== $manyToOne || self::isEntity($typeName)) {
                if (!self::isEntity($typeName)) {
                    throw new MappingException("{$class}::\${$p->name} must be typed with an entity to hold a many-to-one relation");
                }
                $relations[$p->name] = ['kind' => 'many-to-one', 'target' => $typeName, 'column' => $manyToOne->column ?? self::snake($p->name).'_id', 'nullable' => $type->allowsNull()];
            } else {
                $column = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance();
                $fields[$p->name] = [
                    'column' => $column->name ?? self::snake($p->name),
                    'type' => $typeName,
                    'nullable' => $type->allowsNull(),
                ];
                if ([] !== $p->getAttributes(Id::class)) {
                    $id = $p->name;
                }
                if ([] !== $p->getAttributes(Version::class)) {
                    $version = 'int' === $typeName && !$type->allowsNull() ? $p->name : throw new MappingException("{$class}::\${$p->name} must be an int to hold a version");
                }
            }
        }
        $id ??= isset($fields['id']) ? 'id' : throw new MappingException("$class has no primary key: add an \$id property or mark one with #[Id]");

        return new self($class, $entity->table ?? self::snake($r->getShortName()), $fields, $relations, $id, $version);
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
