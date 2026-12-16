<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

use Eyrie\Closure\Warmer;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Column as ColumnAttribute;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\Metadata;
use Eyrie\Mapping\Trigger;
use Eyrie\Mapping\Unique;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The tables described by the entities.
 *
 * @internal
 */
final class EntitySchema
{
    /** @var array<string, Table> */
    private array $tables = [];

    /**
     * @param iterable<string> $paths files or directories holding the entities
     *
     * @return array<string, Table> by name
     */
    public static function fromPaths(iterable $paths): array
    {
        $classes = [];
        foreach ($paths as $path) {
            foreach (Warmer::files($path) as $file) {
                $classes = [...$classes, ...self::entities($file)];
            }
        }
        sort($classes);

        return new self()->build($classes);
    }

    /** @return list<class-string> */
    private static function entities(string $file): array
    {
        $code = (string) file_get_contents($file);
        if (!str_contains($code, 'Entity')) {
            return [];
        }
        $ast = new NodeTraverser(new NameResolver())->traverse(new ParserFactory()->createForHostVersion()->parse($code) ?? []);
        $classes = [];
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\Class_::class) as $node) {
            $class = (string) $node->namespacedName;
            if (class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @param list<class-string> $classes
     *
     * @return array<string, Table>
     */
    private function build(array $classes): array
    {
        $links = $single = [];
        foreach ($classes as $class) {
            $meta = Metadata::for($class);
            if (isset($this->tables[$meta->table])) {
                throw new MappingException("Two entities are mapped to the table {$meta->table}: $class is the second one");
            }
            $this->tables[$meta->table] = $this->table($meta);
            foreach ($meta->relations as $relation) {
                if ('many-to-many' === $relation['kind']) {
                    $links[$relation['table']] ??= [$meta, $relation];
                } elseif ('one-to-one' === $relation['kind']) {
                    $target = Metadata::for($relation['target']);
                    $single[] = [$target->table, $target->mappedColumn($relation['mappedBy'])];
                }
            }
        }
        foreach ($single as [$table, $column]) {
            if (isset($this->tables[$table])) {
                // unique instead of the plain index of a foreign key
                $this->tables[$table]->indexes = array_values(array_filter($this->tables[$table]->indexes, static fn (array $index) => $index['columns'] !== [$column]));
                $this->tables[$table]->addIndex([$column], true);
            }
        }
        foreach ($links as $name => [$meta, $relation]) {
            $this->tables[$name] ??= self::link($name, $meta, $relation); // a link table can also be an entity
        }
        ksort($this->tables);

        return $this->tables;
    }

    private function table(Metadata $meta): Table
    {
        $class = new \ReflectionClass($meta->class);
        $table = new Table($meta->table);
        $table->primaryKey = $meta->keyColumns();
        $columns = [];
        foreach ($class->getProperties() as $property) {
            $name = $property->name;
            $attribute = ($property->getAttributes(ColumnAttribute::class)[0] ?? null)?->newInstance();
            $relation = $meta->relations[$name] ?? null;
            if (isset($meta->fields[$name])) {
                $field = $meta->fields[$name];
                $columns[$name] = $field['column'];
                $expression = ($property->getAttributes(Generated::class)[0] ?? null)?->newInstance()->expression;
                $table->columns[$field['column']] = self::column($meta, $name, $field['column'], $field['nullable'], $attribute)->computedBy($expression);
            } elseif ('many-to-one' === ($relation['kind'] ?? null)) {
                $target = Metadata::for($relation['target']);
                $columns[$name] = $relation['column'];
                $table->columns[$relation['column']] = self::reference($target, $relation['column'], $relation['nullable']);
                $table->foreignKeys[$relation['column']] = ['table' => $target->table, 'column' => $target->idColumn(), 'cascade' => false];
            } else {
                continue;
            }
            foreach ([Unique::class => true, Index::class => false] as $type => $unique) {
                foreach ($property->getAttributes($type) as $attribute) {
                    self::addIndex($table, [$columns[$name]], $unique, $attribute->newInstance());
                }
            }
        }
        foreach ([Unique::class => true, Index::class => false] as $type => $unique) {
            foreach ($class->getAttributes($type) as $attribute) {
                $index = $attribute->newInstance();
                if ([] === $index->properties && null === $index->expression) {
                    throw new MappingException("An index of {$meta->class} has no property and no expression");
                }
                self::addIndex($table, array_map(
                    static fn (string $property) => $columns[$property] ?? throw new MappingException("{$meta->class}::\${$property} is not a column: it cannot be indexed"),
                    $index->properties,
                ), $unique, $index);
            }
        }
        foreach ($class->getAttributes(Trigger::class) as $attribute) {
            $trigger = $attribute->newInstance();
            if (isset($table->triggers[$trigger->name])) {
                throw new MappingException("{$meta->class} has two triggers named {$trigger->name}: give them a name");
            }
            $table->triggers[$trigger->name] = \sprintf(
                "CREATE OR REPLACE TRIGGER \"%s\" %s %s ON \"%s\"\n    FOR EACH %s%s EXECUTE FUNCTION %s();",
                $trigger->name,
                [] === $trigger->before ? 'AFTER' : 'BEFORE',
                strtoupper(implode(' OR ', [...$trigger->before, ...$trigger->after])),
                $meta->table,
                strtoupper($trigger->each),
                null === $trigger->when ? '' : " WHEN ({$trigger->when})",
                $trigger->function,
            );
        }
        foreach (array_keys($table->foreignKeys) as $column) {
            $table->addIndex([$column], false); // PostgreSQL does not index the foreign keys by itself
        }

        return $table;
    }

    /** @param list<string> $columns */
    private static function addIndex(Table $table, array $columns, bool $unique, Index|Unique $index): void
    {
        null === $index->where && null === $index->using && null === $index->expression
            ? $table->addIndex($columns, $unique)
            : $table->addCustomIndex($columns, $unique, $index->where, $index->using, $index->expression);
    }

    private static function column(Metadata $meta, string $property, string $name, bool $nullable, ?ColumnAttribute $attribute): Column
    {
        $phpType = $meta->fields[$property]['type'];
        if (null !== $attribute?->type) {
            $type = ColumnType::normalize($attribute->type);
            if ('array' === $phpType && str_ends_with($type, '[]')) {
                throw new MappingException("{$meta->class}::\${$property}: the arrays of PostgreSQL are not supported, use JSONB");
            }

            return new Column($name, $type, $nullable, $attribute->default);
        }
        [$type, $compatible] = ColumnType::of($phpType) ?? throw new MappingException("{$meta->class}::\${$property} needs the type of its column: #[Column(type: '...')]");

        return new Column($name, $type, $nullable, $attribute?->default, $meta->keys === [$property] && 'bigint' === $type && null === $attribute?->default, $compatible);
    }

    /** A column holding the primary key of an entity. */
    private static function reference(Metadata $target, string $name, bool $nullable): Column
    {
        $attribute = (new \ReflectionProperty($target->class, $target->id)->getAttributes(ColumnAttribute::class)[0] ?? null)?->newInstance();
        $id = self::column($target, $target->id, $name, $nullable, $attribute);

        return new Column($name, $id->type, $nullable, compatible: $id->compatible);
    }

    /** @param array{target: class-string, column: string, targetColumn: string} $relation */
    private static function link(string $name, Metadata $meta, array $relation): Table
    {
        $table = new Table($name);
        $sides = [$relation['column'] => $meta, $relation['targetColumn'] => Metadata::for($relation['target'])];
        foreach ($sides as $column => $side) {
            $table->columns[$column] = self::reference($side, $column, false);
            $table->foreignKeys[$column] = ['table' => $side->table, 'column' => $side->idColumn(), 'cascade' => true];
        }
        $table->primaryKey = array_keys($sides);
        $table->addIndex([$relation['targetColumn']], false);

        return $table;
    }
}
