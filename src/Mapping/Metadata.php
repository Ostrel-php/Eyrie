<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;

/**
 * The fields are the values stored in one column. The ones of a value object of several columns are named by their path:
 * `total.amount`.
 *
 * @phpstan-type Field array{column: string, type: string, nullable: bool, sqlType: ?string, default: ?string, comment: ?string}
 * @phpstan-type ValueObjects array{class: class-string, nullable: bool, properties: non-empty-list<string>, required: list<string>}
 * @phpstan-type ManyToOneRelation array{kind: 'many-to-one', target: class-string, names: string|array<string, string>|null, nullable: bool}
 * @phpstan-type OneToManyRelation array{kind: 'one-to-many', target: class-string, mappedBy: string, orderBy: array<string, bool>, indexBy: ?string}
 * @phpstan-type OneToOneRelation array{kind: 'one-to-one', target: class-string, mappedBy: string, nullable: true}
 * @phpstan-type ManyToManyRelation array{kind: 'many-to-many', target: class-string, table: string, column: string, targetColumn: string, orderBy: array<string, bool>, indexBy: ?string}
 * @phpstan-type Relation ManyToOneRelation|OneToManyRelation|OneToOneRelation|ManyToManyRelation
 *
 * @internal
 */
final class Metadata
{
    /** @var array<class-string, self> immutable and bounded by the number of classes: safe in worker mode */
    private static array $cache = [];

    /** The primary key as a single property, for the table of a many-to-many relation. */
    public string $id {
        get => 1 === \count($this->keys) && isset($this->fields[$this->keys[0]])
            ? $this->keys[0]
            : throw new MappingException("The primary key of {$this->class} is composite, or a relation: a many-to-many relation cannot refer to it, map its table with an entity");
    }
    // computed on first use, as they need the mapping of other entities, which may refer to this one
    /** @var array<string, non-empty-array<string, string>> */
    private array $columns = [];
    /** @var array<string, string> */
    private array $nullColumns = [];
    /** @var non-empty-array<string, Field>|null */
    private ?array $keyFields = null;
    private bool $resolving = false;
    /** @var list<string>|null */
    private ?array $selected = null;
    /** @var non-empty-list<array{columns: non-empty-list<string>, where: ?string}>|null */
    private ?array $uniqueKeys = null;

    /**
     * @param class-string                $class
     * @param array<string, Field>        $fields     by path, in declaration order
     * @param array<string, ValueObjects> $objects    value objects of several columns, by path: their properties, and the paths of the fields that are never null in them
     * @param array<string, Relation>     $relations
     * @param non-empty-list<string>      $keys       properties of the primary key: fields or many-to-one relations
     * @param string|null                 $version    property of the version, checked on write
     * @param list<string>                $generated  properties computed by the database
     * @param string|null                 $softDelete property of the date of deletion: see #[SoftDelete]
     * @param string|null                 $tenant     property of the tenant: see #[Tenant]
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
        public readonly array $objects,
        public readonly array $relations,
        public readonly array $keys,
        public readonly ?string $version,
        public readonly array $generated,
        public readonly ?string $softDelete = null,
        public readonly ?string $tenant = null,
    ) {
    }

    /** @param class-string $class */
    public static function for(string $class): self
    {
        return self::$cache[$class] ??= self::load($class);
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

    /**
     * The columns of a property. A single value has one, with an empty path. The ones of a value object, or of a relation
     * to an entity, are given by path: in the object, or in the primary key of the entity.
     *
     * @return non-empty-array<string, string>
     */
    public function columns(string $property): array
    {
        return $this->columns[$property] ??= match (true) {
            isset($this->fields[$property]) => ['' => $this->fields[$property]['column']],
            isset($this->objects[$property]) => $this->objectColumns($property),
            default => $this->foreignKey($property),
        };
    }

    /** @return non-empty-array<string, string> */
    private function objectColumns(string $property): array
    {
        $columns = array_map(static fn (array $field) => $field['column'], self::under($property, $this->fields));

        return [] !== $columns ? $columns : throw new LogicException("{$this->class}::\$$property has no column");
    }

    /** The column that is null when a value object or a relation is: another property does not write it. */
    public function nullColumn(string $property): string
    {
        return $this->nullColumns[$property] ??= $this->findNullColumn($property);
    }

    /**
     * The fields of the primary key by path, `order.id` for the one of a relation, with their columns in this table.
     *
     * @return non-empty-array<string, Field>
     */
    public function keyFields(): array
    {
        if (null !== $this->keyFields) {
            return $this->keyFields;
        }
        if ($this->resolving) {
            throw new MappingException("The primary key of {$this->class} refers to itself");
        }
        $this->resolving = true;
        $fields = [];
        foreach ($this->keys as $property) {
            if (isset($this->fields[$property])) {
                $fields[$property] = $this->fields[$property];
                continue;
            }
            $columns = $this->columns($property);
            foreach (self::for($this->relation($property)['target'])->keyFields() as $path => $field) {
                $fields["$property.$path"] = ['column' => $columns[$path]] + $field;
            }
        }
        $this->resolving = false;

        return $this->keyFields = $fields;
    }

    /** The column of the date of deletion, null without #[SoftDelete]. */
    public function softDeleteColumn(): ?string
    {
        return null === $this->softDelete ? null : $this->fields[$this->softDelete]['column'];
    }

    /** The column of the tenant, null without #[Tenant]. */
    public function tenantColumn(): ?string
    {
        return null === $this->tenant ? null : array_values($this->columns($this->tenant))[0];
    }

    /** @return non-empty-array<string, string> the columns of the primary key by path */
    public function keyColumns(): array
    {
        return array_map(static fn (array $field) => $field['column'], $this->keyFields());
    }

    /**
     * The keys that identify a row: the primary key, then the #[Unique] on columns, with the condition of a partial one.
     *
     * @return non-empty-list<array{columns: non-empty-list<string>, where: ?string}>
     */
    public function uniqueKeys(): array
    {
        if (null !== $this->uniqueKeys) {
            return $this->uniqueKeys;
        }
        $keys = [['columns' => array_values($this->keyColumns()), 'where' => null]];
        $class = new \ReflectionClass($this->class);
        foreach ($class->getProperties() as $property) {
            foreach ($property->getAttributes(Unique::class) as $attribute) {
                $unique = $attribute->newInstance();
                if (null === $unique->expression) {
                    $keys[] = ['columns' => array_values($this->columns($property->name)), 'where' => $unique->where];
                }
            }
        }
        foreach ($class->getAttributes(Unique::class) as $attribute) {
            $unique = $attribute->newInstance();
            $columns = array_merge(...array_map(fn (string $property) => array_values($this->columns($property)), $unique->properties));
            if (null === $unique->expression && [] !== $columns) {
                $keys[] = ['columns' => $columns, 'where' => $unique->where];
            }
        }

        return $this->uniqueKeys = $keys;
    }

    /** @return list<string> the columns read by a query: the ones of the fields, then of the relations of the primary key */
    public function selected(): array
    {
        return $this->selected ??= [
            ...array_column($this->fields, 'column'),
            ...array_merge(...array_map(fn (string $property) => array_values($this->columns($property)), array_values(array_diff($this->keys, array_keys($this->fields))))),
        ];
    }

    /**
     * The ones of a list by path that are under a path, without it.
     *
     * @template T
     *
     * @param array<string, T> $values
     *
     * @return array<string, T>
     */
    public static function under(string $path, array $values): array
    {
        $found = [];
        foreach ($values as $key => $value) {
            if (str_starts_with($key, $path.'.')) {
                $found[substr($key, \strlen($path) + 1)] = $value;
            }
        }

        return $found;
    }

    /** @return non-empty-array<string, string> */
    private function foreignKey(string $property): array
    {
        $relation = $this->relation($property);
        if ('many-to-one' !== $relation['kind']) {
            throw new MappingException("{$this->class}::\${$property} must be typed with an entity: #[ReferencedBy] names the property holding the foreign key");
        }
        $names = $relation['names'];
        $fields = self::for($relation['target'])->keyFields();
        $columns = $used = [];
        foreach ($fields as $path => $field) {
            $name = $path;
            while (\is_array($names) && !isset($names[$name]) && str_contains($name, '.')) {
                $name = substr($name, 0, (int) strrpos($name, '.')); // `order` names the column of `order.id`
            }
            $used[$name] = true;
            $columns[$path] = match (true) {
                \is_array($names) => $names[$name] ?? throw new MappingException("#[ForeignKey] of {$this->class}::\${$property} needs the column of \"$name\", a part of the primary key of {$relation['target']}"),
                1 === \count($fields) => $names ?? self::snake($property).'_id',
                null === $names => self::snake($property).'_'.$field['column'],
                default => throw new MappingException("The primary key of {$relation['target']} has several columns: #[ForeignKey] of {$this->class}::\${$property} gives them by property, such as ['".self::shorten((string) array_key_first($fields), $fields)."' => '$names']"),
            };
        }
        if (\count(array_unique($columns)) < \count($columns) || (\is_array($names) && [] !== array_diff_key($names, $used))) {
            throw new MappingException("#[ForeignKey] of {$this->class}::\${$property} must give one column to each property of the primary key of {$relation['target']}: ".implode(', ', array_map(static fn (string $path) => self::shorten($path, $fields), array_keys($fields))));
        }

        return $columns;
    }

    /**
     * The name of a part of a primary key in #[ForeignKey]: `order` for `order.id`, when it is the only one in `order`.
     *
     * @param array<string, Field> $fields
     */
    private static function shorten(string $path, array $fields): string
    {
        while (false !== ($end = strrpos($path, '.')) && 1 === \count(self::under(substr($path, 0, $end), $fields))) {
            $path = substr($path, 0, $end);
        }

        return $path;
    }

    private function findNullColumn(string $property): string
    {
        if (isset($this->objects[$property])) {
            return $this->fields[$this->objects[$property]['required'][0] ?? throw new MappingException("{$this->class}::\${$property} cannot be compared with null: each of its properties can be null")]['column'];
        }
        $others = array_column($this->fields, 'column');
        foreach ($this->relations as $other => $relation) {
            if ($other !== $property && 'many-to-one' === $relation['kind']) {
                array_push($others, ...array_values($this->columns($other)));
            }
        }
        $columns = array_values($this->columns($property));

        return array_values(array_diff($columns, $others))[0] ?? $columns[0];
    }

    /** @param class-string $class */
    private static function load(string $class): self
    {
        $r = new \ReflectionClass($class);
        $entity = ($r->getAttributes(Entity::class)[0] ?? null)?->newInstance()
            ?? throw new MappingException("$class has no #[Entity] attribute");

        $fields = $objects = $relations = $generated = [];
        $keys = [];
        $version = $softDelete = $tenant = null;
        foreach ($r->getProperties() as $p) {
            if (self::isIgnored($p)) {
                continue;
            }
            [$type, $typeName] = self::type($p, "{$class}::\${$p->name}");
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
                $relations[$p->name] = ['kind' => 'many-to-many', 'target' => $linkedBy->entity, 'table' => $linkedBy->table, 'column' => $column, 'targetColumn' => $targetColumn, 'orderBy' => self::order($linkedBy->orderBy, "{$class}::\${$p->name}"), 'indexBy' => $linkedBy->indexBy];
            } elseif (null !== $referencedBy) {
                $relations[$p->name] = match (true) {
                    'array' === $typeName => ['kind' => 'one-to-many', 'target' => $referencedBy->entity, 'mappedBy' => $referencedBy->property, 'orderBy' => self::order($referencedBy->orderBy, "{$class}::\${$p->name}"), 'indexBy' => $referencedBy->indexBy],
                    [] !== $referencedBy->orderBy || null !== $referencedBy->indexBy => throw new MappingException("{$class}::\${$p->name} is a single entity: orderBy and indexBy are for a collection"),
                    $typeName === $referencedBy->entity && $type->allowsNull() => ['kind' => 'one-to-one', 'target' => $referencedBy->entity, 'mappedBy' => $referencedBy->property, 'nullable' => true],
                    default => throw new MappingException("{$class}::\${$p->name} must be an array, or ?{$referencedBy->entity} when a single one refers to this entity"),
                };
            } elseif (null !== $foreignKey || self::isEntity($typeName)) {
                if (!self::isEntity($typeName)) {
                    throw new MappingException("{$class}::\${$p->name} must be typed with an entity to hold a foreign key");
                }
                $relations[$p->name] = ['kind' => 'many-to-one', 'target' => $typeName, 'names' => $foreignKey?->column, 'nullable' => $type->allowsNull()];
            } else {
                self::map($class, $p, $p->name, '', false, [], $fields, $objects);
                foreach ([Generated::class, Version::class] as $attribute) {
                    if (isset($objects[$p->name]) && [] !== $p->getAttributes($attribute)) {
                        throw new MappingException("{$class}::\${$p->name} has several columns: it cannot be a version, nor be generated");
                    }
                }
                if ([] !== $p->getAttributes(Generated::class)) {
                    $generated[] = $p->name;
                }
                if ([] !== $p->getAttributes(Version::class)) {
                    $version = 'int' === $typeName && !$type->allowsNull() ? $p->name : throw new MappingException("{$class}::\${$p->name} must be an int to hold a version");
                }
            }
            if ([] !== $p->getAttributes(SoftDelete::class)) {
                $softDelete = null === $softDelete && isset($fields[$p->name]) && \DateTimeImmutable::class === $typeName && $type->allowsNull()
                    ? $p->name
                    : throw new MappingException("{$class}::\${$p->name} must be a ?DateTimeImmutable to hold the date of deletion, and the only #[SoftDelete] of the entity");
            }
            if ([] !== $p->getAttributes(Tenant::class)) {
                $tenant = null === $tenant && (isset($fields[$p->name]) || 'many-to-one' === ($relations[$p->name]['kind'] ?? null))
                    ? $p->name
                    : throw new MappingException("{$class}::\${$p->name} must be a column or a many-to-one relation to hold the tenant, and the only #[Tenant] of the entity");
            }
            if ([] !== $p->getAttributes(PrimaryKey::class)) {
                if ($type->allowsNull() || isset($objects[$p->name]) || 'many-to-one' !== ($relations[$p->name]['kind'] ?? 'many-to-one')) {
                    throw new MappingException("{$class}::\${$p->name} cannot be in a primary key: it can be null, or is not a column");
                }
                $keys[] = $p->name;
            }
        }
        if ([] !== $objects) {
            foreach (array_count_values(array_column($fields, 'column')) as $column => $count) {
                if (1 < $count) {
                    throw new MappingException("Two properties of $class use the column \"$column\": give one of them another name with #[Column]");
                }
            }
        }
        if ([] === $keys) {
            $keys = isset($fields['id']) ? ['id'] : throw new MappingException("$class has no primary key: add an \$id property or mark one with #[PrimaryKey]");
        }

        $meta = new self($class, $entity->table ?? self::snake($r->getShortName()), $fields, $objects, $relations, $keys, $version, $generated, $softDelete, $tenant);
        if (null !== $tenant && 1 !== \count($meta->columns($tenant))) {
            throw new MappingException("{$class}::\${$tenant} has several columns: a tenant is one column");
        }

        return $meta;
    }

    /**
     * Maps a property to its column, or each property of a value object to its own.
     *
     * @param class-string                $class    the entity
     * @param string                      $prefix   start of the name of the column
     * @param bool                        $nullable whether the value object around the property can be null
     * @param list<string>                $around   classes of the value objects around the property
     * @param array<string, Field>        $fields
     * @param array<string, ValueObjects> $objects
     *
     * @return list<string> the paths of the fields that are never null in the value object around the property
     */
    private static function map(string $class, \ReflectionProperty $p, string $path, string $prefix, bool $nullable, array $around, array &$fields, array &$objects): array
    {
        $name = "{$class}::\$".str_replace('.', '->', $path);
        [$type, $typeName] = self::type($p, $name);
        $column = ($p->getAttributes(Column::class)[0] ?? null)?->newInstance();
        $definition = ($p->getAttributes(ValueObject::class)[0] ?? null)?->newInstance();
        $own = class_exists($typeName) ? $definition ?? (new \ReflectionClass($typeName)->getAttributes(ValueObject::class)[0] ?? null)?->newInstance() : null;
        if (null === $own || null !== $own->from || null !== $own->to) {
            if (!Converter::supports($typeName, $definition)) {
                throw new MappingException("$name: a $typeName cannot be stored in a column. Add #[ValueObject] to the property, or to its class");
            }
            $columnName = $prefix.($column->name ?? self::snake($p->name));
            $fields[$path] = [
                'column' => $columnName,
                'type' => $typeName,
                'nullable' => $nullable || $type->allowsNull(),
                'sqlType' => $column?->type,
                'default' => $column?->default,
                'comment' => $column?->comment,
            ];

            return $type->allowsNull() ? [] : [$path];
        }
        \assert(class_exists($typeName)); // it has #[ValueObject]
        if (\in_array($typeName, $around, true)) {
            throw new MappingException("$name: a $typeName cannot contain another one");
        }
        if (null !== $column?->type || null !== $column?->default || null !== $column?->comment) {
            throw new MappingException("$name has several columns: set their types, default values and comments in $typeName");
        }
        $columnName = $column->name ?? self::snake($p->name);
        $required = $properties = [];
        foreach (new \ReflectionClass($typeName)->getProperties() as $property) {
            if (self::isIgnored($property)) {
                continue;
            }
            foreach ([PrimaryKey::class, Version::class, Generated::class, Index::class, Unique::class, Check::class, ForeignKey::class, ReferencedBy::class, LinkedBy::class, SoftDelete::class, Tenant::class] as $attribute) {
                if ([] !== $property->getAttributes($attribute)) {
                    throw new MappingException(\sprintf('%s::$%s: #[%s] is for the property of an entity, not of a value object', $typeName, $property->name, new \ReflectionClass($attribute)->getShortName()));
                }
            }
            if (self::isEntity(self::type($property, "{$typeName}::\${$property->name}")[1])) {
                throw new MappingException("{$typeName}::\${$property->name}: a value object cannot hold an entity. Keep the relation in the entity, or store its key");
            }
            $properties[] = $property->name;
            array_push($required, ...self::map($class, $property, "$path.{$property->name}", $prefix.('' === $columnName ? '' : $columnName.'_'), $nullable || $type->allowsNull(), [...$around, $typeName], $fields, $objects));
        }
        if ([] === $properties) {
            throw new MappingException("$name: $typeName has no property to store");
        }
        if ($type->allowsNull() && [] === $required) {
            throw new MappingException("$name: every property of $typeName can be null, so null cannot be told from an empty $typeName");
        }
        $objects[$path] = ['class' => $typeName, 'nullable' => $type->allowsNull(), 'properties' => $properties, 'required' => $required];

        return $type->allowsNull() ? [] : $required;
    }

    /** A virtual property holds no value: its hooks compute it. */
    private static function isIgnored(\ReflectionProperty $p): bool
    {
        return $p->isStatic() || $p->isVirtual() || [] !== $p->getAttributes(NotMapped::class);
    }

    /** @return array{\ReflectionNamedType, string} the type of a property, and its name */
    private static function type(\ReflectionProperty $p, string $name): array
    {
        $type = $p->getType();
        if (!$type instanceof \ReflectionNamedType) {
            throw new MappingException("$name must have a single named type");
        }

        // before PHP 8.5, reflection does not resolve self
        return [$type, 'self' === $type->getName() ? $p->getDeclaringClass()->name : $type->getName()];
    }

    /** @phpstan-assert-if-true class-string $class */
    private static function isEntity(string $class): bool
    {
        return class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Entity::class);
    }

    /**
     * @param array<mixed> $orderBy
     *
     * @return array<string, bool> whether each property is sorted in descending order
     */
    private static function order(array $orderBy, string $collection): array
    {
        $order = [];
        foreach ($orderBy as $property => $direction) {
            if (!\is_string($property) || !$direction instanceof \SortDirection) {
                throw new MappingException("$collection: orderBy gives a \SortDirection to each property, such as ['position' => \SortDirection::Ascending]");
            }
            $order[$property] = \SortDirection::Descending === $direction;
        }

        return $order;
    }

    /**
     * Checks the order and the keys of a collection against the properties of its entity.
     *
     * @throws MappingException
     */
    public function checkCollection(string $property): void
    {
        $relation = $this->relation($property);
        if ('one-to-many' !== $relation['kind'] && 'many-to-many' !== $relation['kind']) {
            return;
        }
        $target = self::for($relation['target']);
        foreach (array_keys($relation['orderBy']) as $sorted) {
            if (!isset($target->fields[$sorted])) {
                throw new MappingException("{$this->class}::\${$property} is ordered by {$target->class}::\$".str_replace('.', '->', $sorted).', which is not a property stored in a column: name one, or the path of one in a value object, such as price.amount');
            }
        }
        if (null !== $relation['indexBy']) {
            $field = $target->fields[$relation['indexBy']] ?? throw new MappingException("{$this->class}::\${$property} is indexed by {$target->class}::\${$relation['indexBy']}, which is not a property stored in a column");
            if ($field['nullable'] || !(\in_array($field['type'], ['int', 'string'], true) || is_subclass_of($field['type'], \BackedEnum::class))) {
                throw new MappingException("{$this->class}::\${$property} is indexed by {$target->class}::\${$relation['indexBy']}, which must be an int, a string or a backed enum that cannot be null");
            }
        }
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
