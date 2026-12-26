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
use Eyrie\Mapping\Check;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;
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
            foreach ($meta->relations as $property => $relation) {
                $meta->checkCollection($property);
                if ('many-to-many' === $relation['kind']) {
                    $links[$relation['table']] ??= [$meta, $relation];
                } elseif ('one-to-one' === $relation['kind']) {
                    $target = Metadata::for($relation['target']);
                    $single[] = [$target->table, array_values($target->columns($relation['mappedBy']))];
                }
            }
        }
        foreach ($single as [$table, $columns]) {
            if (isset($this->tables[$table])) {
                // unique instead of the plain index of a foreign key
                $this->tables[$table]->indexes = array_values(array_filter($this->tables[$table]->indexes, static fn (array $index) => $index['columns'] !== $columns));
                $this->tables[$table]->addIndex($columns, true);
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
        $table->primaryKey = array_values($meta->keyColumns());
        $comment = $class->getAttributes(Entity::class)[0]->newInstance()->comment;
        $table->comment = null === $comment ? null : Table::line($comment);
        foreach ($class->getProperties() as $property) {
            $name = $property->name;
            $relation = $meta->relations[$name] ?? null;
            if (isset($meta->fields[$name])) {
                $expression = ($property->getAttributes(Generated::class)[0] ?? null)?->newInstance()->expression;
                self::add($table, $column = self::column($meta, $name)->computedBy($expression));
                if (\in_array($name, $meta->generated, true) && null === $column->generated && null === $column->default) {
                    $table->computed[] = $column->name;
                }
            } elseif (isset($meta->objects[$name])) {
                foreach (array_keys($meta->columns($name)) as $path) {
                    self::add($table, self::column($meta, "$name.$path"));
                }
            } elseif ('many-to-one' === ($relation['kind'] ?? null)) {
                $target = Metadata::for($relation['target']);
                $columns = $meta->columns($name);
                $comment = ($property->getAttributes(ForeignKey::class)[0] ?? null)?->newInstance()->comment;
                foreach ($columns as $path => $column) {
                    self::add($table, self::reference($target, $path, $column, $relation['nullable'])->commented($comment));
                }
                $table->foreignKeys[] = ['table' => $target->table, 'columns' => array_combine($columns, $target->keyColumns()), 'cascade' => false];
            } else {
                continue;
            }
            foreach ([Unique::class => true, Index::class => false] as $type => $unique) {
                foreach ($property->getAttributes($type) as $attribute) {
                    self::addIndex($table, array_values($meta->columns($name)), $unique, $attribute->newInstance());
                }
            }
        }
        foreach ([Unique::class => true, Index::class => false] as $type => $unique) {
            foreach ($class->getAttributes($type) as $attribute) {
                $index = $attribute->newInstance();
                if ([] === $index->properties && null === $index->expression) {
                    throw new MappingException("An index of {$meta->class} has no property and no expression");
                }
                self::addIndex($table, array_merge(...array_map(
                    static fn (string $property) => isset($meta->fields[$property]) || isset($meta->objects[$property]) || 'many-to-one' === ($meta->relations[$property]['kind'] ?? null)
                        ? array_values($meta->columns($property))
                        : throw new MappingException("{$meta->class}::\${$property} is not a column: it cannot be indexed"),
                    $index->properties,
                )), $unique, $index);
            }
        }
        foreach ([...$class->getAttributes(Check::class), ...array_merge(...array_map(static fn (\ReflectionProperty $property) => $property->getAttributes(Check::class), $class->getProperties()))] as $attribute) {
            $table->addCheck($attribute->newInstance()->expression);
        }
        foreach ($class->getAttributes(Trigger::class) as $attribute) {
            $trigger = $attribute->newInstance();
            if (isset($table->triggers[$trigger->name])) {
                throw new MappingException("{$meta->class} has two triggers named {$trigger->name}: give them a name");
            }
            $table->triggers[$trigger->name] = $trigger;
        }
        // every query of the entity reads them: first, so that the index of a foreign key to the tenant is not repeated
        $tenant = $meta->tenantColumn();
        $hidden = array_values(array_filter([$tenant, $meta->softDeleteColumn()]));
        if ([] !== $hidden) {
            $table->addIndex($hidden, false);
        }
        foreach ($table->foreignKeys as $key) {
            $table->addIndex(array_keys($key['columns']), false); // PostgreSQL does not index the foreign keys by itself
        }
        if (null !== $tenant) {
            foreach (\array_slice($meta->uniqueKeys(), 1) as $unique) {
                if (!\in_array($tenant, $unique['columns'], true)) {
                    $table->warnings[] = \sprintf('The unique key (%s) of %s does not contain its #[Tenant]: two tenants cannot have the same value', implode(', ', $unique['columns']), $meta->class);
                }
            }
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

    /**
     * Adds a column. The one that several properties share is the one of a field before the one of a relation, and cannot be
     * null when one of them cannot.
     */
    private static function add(Table $table, Column $column): void
    {
        $shared = $table->columns[$column->name] ?? null;
        if (null === $shared) {
            $table->columns[$column->name] = $column;

            return;
        }
        $kept = [] === array_filter([$shared->identity, $shared->default, $shared->generated]) ? $column : $shared;
        $table->columns[$column->name] = new Column($kept->name, $kept->type, $shared->nullable && $column->nullable, $kept->default, $kept->identity, $kept->compatible, $kept->generated, $kept->comment ?? $shared->comment ?? $column->comment);
    }

    /** @param string $path the one of a field */
    private static function column(Metadata $meta, string $path): Column
    {
        ['column' => $name, 'type' => $phpType, 'nullable' => $nullable, 'sqlType' => $sqlType, 'default' => $default, 'comment' => $comment] = $meta->fields[$path];
        if (null !== $sqlType) {
            $type = ColumnType::normalize($sqlType);
            if ('array' === $phpType && str_ends_with($type, '[]')) {
                throw new MappingException("{$meta->class}::\$$path: the arrays of PostgreSQL are not supported, use JSONB");
            }

            return new Column($name, $type, $nullable, $default)->commented($comment);
        }
        [$type, $compatible] = ColumnType::of($phpType) ?? throw new MappingException("{$meta->class}::\$$path needs the type of its column: #[Column(type: '...')]");

        return new Column($name, $type, $nullable, $default, $meta->keys === [$path] && 'bigint' === $type && null === $default, $compatible)->commented($comment);
    }

    /** A column holding a part of the primary key of an entity, given by its path in this key. */
    private static function reference(Metadata $target, string $path, string $name, bool $nullable): Column
    {
        $property = explode('.', $path, 2);
        if (isset($property[1])) {
            return self::reference(Metadata::for($target->relation($property[0])['target']), $property[1], $name, $nullable);
        }
        $id = self::column($target, $path);

        return new Column($name, $id->type, $nullable, compatible: $id->compatible);
    }

    /** @param array{target: class-string, column: string, targetColumn: string} $relation */
    private static function link(string $name, Metadata $meta, array $relation): Table
    {
        $table = new Table($name);
        $sides = [$relation['column'] => $meta, $relation['targetColumn'] => Metadata::for($relation['target'])];
        foreach ($sides as $column => $side) {
            $table->columns[$column] = self::reference($side, $side->id, $column, false);
            $table->foreignKeys[] = ['table' => $side->table, 'columns' => [$column => $side->idColumn()], 'cascade' => true];
        }
        $table->primaryKey = array_keys($sides);
        $table->addIndex([$relation['targetColumn']], false);

        return $table;
    }
}
