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
 */
final class Metadata
{
    /** @var array<class-string, self> immutable and bounded by the number of classes: safe in worker mode */
    private static array $cache = [];

    /**
     * @param class-string         $class
     * @param array<string, Field> $fields property => column, in declaration order
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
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

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $entity = ($r->getAttributes(Entity::class)[0] ?? null)?->newInstance()
            ?? throw new MappingException("$class has no #[Entity] attribute");

        $fields = [];
        foreach ($r->getProperties() as $p) {
            if ($p->isStatic()) {
                continue;
            }
            $type = $p->getType();
            if (!$type instanceof \ReflectionNamedType) {
                throw new MappingException("{$class}::\${$p->name} must have a single named type");
            }
            $column = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance();
            $fields[$p->name] = [
                'column' => $column->name ?? self::snake($p->name),
                'type' => $type->getName(),
                'nullable' => $type->allowsNull(),
            ];
        }

        return new self($class, $entity->table ?? self::snake($r->getShortName()), $fields);
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
