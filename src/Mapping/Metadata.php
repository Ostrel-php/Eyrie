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
 * @phpstan-type Relation ManyToOneRelation|OneToManyRelation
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
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
        public readonly array $relations,
        public readonly string $id,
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

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $entity = ($r->getAttributes(Entity::class)[0] ?? null)?->newInstance()
            ?? throw new MappingException("$class has no #[Entity] attribute");

        $fields = $relations = [];
        $id = null;
        foreach ($r->getProperties() as $p) {
            if ($p->isStatic()) {
                continue;
            }
            $type = $p->getType();
            if (!$type instanceof \ReflectionNamedType) {
                throw new MappingException("{$class}::\${$p->name} must have a single named type");
            }
            $oneToMany = ($p->getAttributes(OneToMany::class)[0] ?? null)?->newInstance();
            $manyToOne = ($p->getAttributes(ManyToOne::class)[0] ?? null)?->newInstance();
            if (null !== $oneToMany) {
                if ('array' !== $type->getName()) {
                    throw new MappingException("{$class}::\${$p->name} must be an array to hold a one-to-many relation");
                }
                $relations[$p->name] = ['kind' => 'one-to-many', 'target' => $oneToMany->target, 'mappedBy' => $oneToMany->mappedBy];
            } elseif (null !== $manyToOne || self::isEntity($type->getName())) {
                $target = $type->getName();
                if (!self::isEntity($target)) {
                    throw new MappingException("{$class}::\${$p->name} must be typed with an entity to hold a many-to-one relation");
                }
                $relations[$p->name] = ['kind' => 'many-to-one', 'target' => $target, 'column' => $manyToOne->column ?? self::snake($p->name).'_id', 'nullable' => $type->allowsNull()];
            } else {
                $column = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance();
                $fields[$p->name] = [
                    'column' => $column->name ?? self::snake($p->name),
                    'type' => $type->getName(),
                    'nullable' => $type->allowsNull(),
                ];
                if ([] !== $p->getAttributes(Id::class)) {
                    $id = $p->name;
                }
            }
        }
        $id ??= isset($fields['id']) ? 'id' : throw new MappingException("$class has no primary key: add an \$id property or mark one with #[Id]");

        return new self($class, $entity->table ?? self::snake($r->getShortName()), $fields, $relations, $id);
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
