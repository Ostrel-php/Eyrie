<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Rector;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\NotMapped;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use Eyrie\Mapping\Version;
use PhpParser\BuilderHelpers;
use PhpParser\Comment\Doc;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\VerbosityLevel;
use Rector\PhpParser\AstResolver;
use Rector\PhpParser\Node\Value\ValueResolver;
use Rector\Rector\AbstractRector;

/**
 * Converts the entities of Doctrine, mapped with attributes, to the ones of Eyrie: the tables stay the same. What has no
 * equivalent keeps its Doctrine attribute, with the arguments that are left to handle.
 *
 * @phpstan-type Attributes array<string, non-empty-list<Attribute>>
 * @phpstan-type Arguments array<string, Expr>
 */
final class DoctrineEntityRector extends AbstractRector
{
    private const string ORM = 'Doctrine\ORM\Mapping\\';

    /** The arguments that have an equivalent, or that Eyrie finds by itself, by attribute. The comment is an option. */
    private const array CONVERTED = [
        'Entity' => [],
        'Embeddable' => [],
        'MappedSuperclass' => ['repositoryClass'],
        'Table' => ['name', 'comment'],
        'Index' => ['name', 'columns', 'fields', 'options'],
        'UniqueConstraint' => ['name', 'columns', 'fields', 'options'],
        'Id' => [],
        'Version' => [],
        'GeneratedValue' => ['strategy'],
        'SequenceGenerator' => ['sequenceName', 'allocationSize', 'initialValue'],
        'Column' => ['name', 'type', 'length', 'precision', 'scale', 'unique', 'nullable', 'enumType', 'index', 'generated', 'comment'],
        'Embedded' => ['class', 'columnPrefix'],
        'ManyToOne' => ['targetEntity', 'inversedBy'],
        'OneToOne' => ['targetEntity', 'mappedBy', 'inversedBy'],
        'OneToMany' => ['targetEntity', 'mappedBy', 'indexBy'],
        'ManyToMany' => ['targetEntity', 'mappedBy', 'inversedBy', 'indexBy'],
        'OrderBy' => ['value'],
        'JoinTable' => ['name', 'joinColumns', 'inverseJoinColumns'],
        'JoinColumn' => ['name', 'referencedColumnName', 'nullable', 'unique', 'comment'],
        'InverseJoinColumn' => ['name', 'referencedColumnName', 'nullable', 'unique'],
    ];

    /** Arguments written with the default value of Doctrine. */
    private const array DEFAULTS = ['fetch' => 'LAZY', 'orphanRemoval' => false, 'cascade' => [], 'insertable' => true, 'updatable' => true];

    /** The types of Doctrine with the ones of their columns on PostgreSQL, null when the type of the property is enough. */
    private const array TYPES = [
        'string' => null, 'ascii_string' => null, 'text' => null, 'integer' => null, 'smallint' => null, 'bigint' => null,
        'boolean' => null, 'float' => null, 'smallfloat' => null, 'json' => null, 'jsonb' => null, 'decimal' => 'NUMERIC',
        'date' => 'DATE', 'date_immutable' => 'DATE', 'time' => 'TIME(0)', 'time_immutable' => 'TIME(0)',
        'datetime' => 'TIMESTAMP(0)', 'datetime_immutable' => 'TIMESTAMP(0)',
        'datetimetz' => 'TIMESTAMPTZ(0)', 'datetimetz_immutable' => 'TIMESTAMPTZ(0)',
        'date_point' => 'TIMESTAMP(0)', 'day_point' => 'DATE', 'time_point' => 'TIME(0)', 'guid' => 'UUID', 'uuid' => 'UUID', 'ulid' => 'UUID',
    ];

    public function __construct(
        private readonly ReflectionProvider $reflections,
        private readonly AstResolver $classes,
        private readonly ValueResolver $values,
    ) {
    }

    public function getNodeTypes(): array
    {
        return [Class_::class, Trait_::class];
    }

    /** @param Class_|Trait_ $node */
    public function refactor(Node $node): ?Node
    {
        $class = $this->getName($node);
        $orm = $this->attributes($node);
        if (null === $class || $this->isConverted($node) || $this->isInherited($class, $orm)) {
            return null;
        }
        $properties = $this->properties($node);
        $ids = array_keys(array_filter($properties, fn (Property|Param $property) => isset($this->attributes($property)['Id'])));
        $columns = isset($orm['Index']) || isset($orm['UniqueConstraint']) ? $this->columns($node, $class) : [];
        $table = isset($orm['Entity']) ? $this->tableName($class, $orm) : null;
        // a child class writes the properties that it inherits
        $setter = (isset($orm['Entity']) || isset($orm['Embeddable'])) && $node instanceof Class_ && !$node->isAbstract() ? Modifiers::PRIVATE_SET : Modifiers::PROTECTED_SET;

        $changed = $isMapped = [] !== array_intersect_key($orm, ['Entity' => 1, 'Embeddable' => 1, 'MappedSuperclass' => 1]);
        foreach ($properties as $name => $property) {
            $attributes = $this->attributes($property);
            if ([] === $attributes) {
                if ($isMapped && !$this->isVirtual($class, $name)) {
                    $property->attrGroups[] = new AttributeGroup([$this->attribute(NotMapped::class)]);
                }
                continue;
            }
            if ($this->isConverted($property)) {
                continue;
            }
            $before = [$property->flags, $property->type];
            try {
                $added = match (true) {
                    isset($attributes['Column']) => $this->column($name, $property, $attributes, $table),
                    isset($attributes['Embedded']) => $this->embedded($name, $property, $attributes),
                    isset($attributes['ManyToOne']), isset($attributes['OneToOne']) && !isset($this->arguments($attributes['OneToOne'][0])['mappedBy']) => $this->toOne($name, $property, $attributes),
                    isset($attributes['OneToOne']), isset($attributes['OneToMany']) => $this->referencedBy($property, $attributes),
                    isset($attributes['ManyToMany']) && $node instanceof Class_ => $this->linkedBy($class, $property, $attributes),
                    default => throw new \DomainException(),
                };
            } catch (\DomainException) {
                continue; // it has no equivalent: the attributes of Doctrine tell that it is still to convert
            }
            if (isset($attributes['Id']) && ['id'] !== $ids) {
                array_unshift($added, $this->attribute(PrimaryKey::class));
            }
            if ($property->isPrivate() || $property->isProtected()) {
                $set = $property->isProtected() ? Modifiers::PROTECTED_SET : $setter;
                $property->flags = $property->flags & ~Modifiers::VISIBILITY_MASK | Modifiers::PUBLIC | (0 === ($property->flags & Modifiers::VISIBILITY_SET_MASK) ? $set : 0);
            }
            $changed = $this->replace($property, $added) || $changed || [] !== $added || $before !== [$property->flags, $property->type];
        }
        if ($isMapped) {
            $this->replace($node, $this->classAttributes($class, $node, $orm, $columns, $table));
        }
        $this->emptyCollections($node, $properties);

        return $changed ? $node : null;
    }

    /**
     * Whether the entity shares its table with another one, or extends one that does: Eyrie has no equivalent.
     *
     * @param Attributes $orm
     */
    private function isInherited(string $class, array $orm): bool
    {
        if (isset($orm['InheritanceType'])) {
            return true;
        }

        return $this->reflections->hasClass($class) && array_any(
            $this->reflections->getClass($class)->getParents(),
            static fn ($parent) => [] !== $parent->getNativeReflection()->getAttributes(self::ORM.'Entity'),
        );
    }

    private function isVirtual(string $class, string $property): bool
    {
        return $this->reflections->getClass($class)->getNativeProperty($property)->isVirtual()->yes();
    }

    private function isConverted(Class_|Trait_|Property|Param $node): bool
    {
        return null !== $this->converted($node);
    }

    /** The first attribute of Eyrie, or the one of the given class. */
    private function converted(Class_|Trait_|Property|Param $node, string $class = 'Eyrie\Mapping\\'): ?Attribute
    {
        return array_find(
            array_merge(...array_map(static fn (AttributeGroup $group) => $group->attrs, $node->attrGroups)),
            fn (Attribute $attribute) => str_starts_with((string) $this->getName($attribute->name), $class),
        );
    }

    /** @return array<string, Property|Param> the properties by name, with the ones of the constructor */
    private function properties(Class_|Trait_ $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            if (!$property->isStatic() && 1 === \count($property->props)) {
                $properties[(string) $this->getName($property)] = $property;
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted()) {
                $properties[(string) $this->getName($param)] = $param;
            }
        }

        return $properties;
    }

    /** @return Attributes the ones of Doctrine, by short name */
    private function attributes(Class_|Trait_|Property|Param $node): array
    {
        $attributes = [];
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = (string) $this->getName($attribute->name);
                if (str_starts_with($name, self::ORM)) {
                    $attributes[substr($name, \strlen(self::ORM))][] = $attribute;
                }
            }
        }

        return $attributes;
    }

    /** @return Arguments by name: the versions of Doctrine do not have the same order */
    private function arguments(Attribute|Expr\New_ $node): array
    {
        $class = (string) $this->getName($node instanceof Attribute ? $node->name : $node->class);
        $reflection = $this->reflections->hasClass($class) ? $this->reflections->getClass($class) : null;
        $names = true === $reflection?->hasConstructor() ? array_map(static fn ($parameter) => $parameter->getName(), $reflection->getConstructor()->getVariants()[0]->getParameters()) : [];
        $arguments = [];
        foreach ($node->args as $i => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                throw new \DomainException();
            }
            $arguments[$arg->name?->toString() ?? $names[$i] ?? throw new \DomainException()] = $arg->value;
        }

        return $arguments;
    }

    /** @param Arguments $arguments */
    private function value(array $arguments, string $name): mixed
    {
        $expr = $arguments[$name] ?? null;
        if (null === $expr || $this->values->isNull($expr)) {
            return null;
        }

        // with true, Rector gives the name of the class for self::LENGTH too
        return $this->values->getValue($expr, $expr instanceof Expr\ClassConstFetch && $this->isName($expr->name, 'class')) ?? throw new \DomainException();
    }

    /** @param Arguments $arguments */
    private function text(array $arguments, string $name): ?string
    {
        $value = $this->value($arguments, $name);

        return null === $value || \is_string($value) ? $value : throw new \DomainException();
    }

    /**
     * The name given to a table or a column, without the backticks that ask Doctrine to quote it.
     *
     * @param Arguments $arguments
     */
    private function name(array $arguments): ?string
    {
        $name = $this->text($arguments, 'name');

        return null === $name ? null : trim($name, '`');
    }

    /** @param Attributes $orm */
    private function tableName(string $class, array $orm): string
    {
        try {
            return (isset($orm['Table']) ? $this->name($this->arguments($orm['Table'][0])) : null) ?? self::underscore($class);
        } catch (\DomainException) {
            return self::underscore($class);
        }
    }

    /** @return array<string, string> the properties of an entity by column, with the ones of its traits and parents */
    private function columns(Class_|Trait_ $node, string $class): array
    {
        $nodes = [$node];
        if ($this->reflections->hasClass($class)) {
            $reflection = $this->reflections->getClass($class);
            foreach ([...$reflection->getTraits(true), ...$reflection->getParents()] as $other) {
                $nodes[] = $this->classes->resolveClassFromClassReflection($other);
            }
        }
        $columns = [];
        foreach ($nodes as $node) {
            foreach ($node instanceof Class_ || $node instanceof Trait_ ? $this->properties($node) : [] as $name => $property) {
                $converted = $this->converted($property, Column::class);
                $columns[(null === $converted ? null : $this->name($this->arguments($converted))) ?? $this->columnName($name, $this->attributes($property))] = $name;
            }
        }

        return $columns;
    }

    /** @param Attributes $orm */
    private function columnName(string $property, array $orm): string
    {
        $relation = isset($orm['ManyToOne']) || isset($orm['OneToOne']);
        try {
            return $this->name($this->arguments(($relation ? $orm['JoinColumn'][0] ?? null : $orm['Column'][0] ?? null) ?? throw new \DomainException())) ?? throw new \DomainException();
        } catch (\DomainException) {
            return self::underscore($property).($relation ? '_id' : '');
        }
    }

    /**
     * @param Attributes $orm
     *
     * @return list<Attribute>
     */
    private function column(string $name, Property|Param $property, array $orm, ?string $table): array
    {
        $arguments = $this->arguments($orm['Column'][0]);
        $phpType = $this->typeName($property) ?? throw new \DomainException();
        $sqlType = $this->sqlType($phpType, $arguments);
        $column = $this->columnName($name, $orm);
        $default = $this->default($phpType, $this->options($arguments)['default'] ?? null);
        $added = [];
        if (isset($orm['GeneratedValue']) && 'SEQUENCE' === $this->value($this->arguments($orm['GeneratedValue'][0]), 'strategy')) {
            $sequence = isset($orm['SequenceGenerator']) ? $this->text($this->arguments($orm['SequenceGenerator'][0]), 'sequenceName') : null;
            $default = \sprintf("nextval('%s')", $sequence ?? (null === $table ? throw new \DomainException() : $table.'_'.$column.'_seq'));
        }
        if (false === $this->value($arguments, 'insertable') && false === $this->value($arguments, 'updatable')) {
            $added[] = $this->attribute(Generated::class);
        }
        if (isset($orm['Version'])) {
            $added[] = 'int' === $phpType ? $this->attribute(Version::class) : throw new \DomainException();
        }
        if ('ulid' === $this->value($arguments, 'type')) {
            $added[] = $this->attribute(ValueObject::class, ['to' => 'toRfc4122']);
        }
        $options = array_filter(['name' => self::snake($name) === $column ? null : $column, 'type' => $sqlType, 'default' => $default, 'comment' => $this->text($this->options($arguments), 'comment')], is_string(...));
        if ([] !== $options) {
            $added[] = $this->attribute(Column::class, $options);
        }
        if (!isset($orm['Id'])) {
            $added = [...$added, ...true === $this->value($arguments, 'unique') ? [$this->attribute(Unique::class)] : [], ...true === $this->value($arguments, 'index') ? [$this->attribute(Index::class)] : []];
        }
        $this->changeType($property, null, !isset($orm['Id']) && true === $this->value($arguments, 'nullable'));

        return $added;
    }

    /**
     * The type to give to the column on PostgreSQL, null when the one of the property is enough.
     *
     * @param Arguments $arguments
     */
    private function sqlType(string $phpType, array $arguments): ?string
    {
        $type = $this->value($arguments, 'type') ?? match (true) {
            \in_array($phpType, ['DateTimeImmutable', 'DateTime'], true) => 'datetime',
            'array' === $phpType => 'json',
            'int' === $phpType => 'integer',
            \in_array($phpType, ['string', 'float', 'bool'], true), $this->reflections->hasClass($phpType) && $this->reflections->getClass($phpType)->isEnum() => 'string',
            default => null,
        };
        if (!\is_string($type) || !\array_key_exists($type, self::TYPES) || (str_starts_with($type, 'json') && 'array' !== $phpType)) {
            throw new \DomainException();
        }
        $length = $this->value($arguments, 'length');

        return match (true) {
            'decimal' === $type => \sprintf('NUMERIC(%d, %d)', self::int($this->value($arguments, 'precision') ?? 10), self::int($this->value($arguments, 'scale') ?? 0)),
            'bigint' === $type && 'string' === $phpType => 'BIGINT',
            'string' === $type && null !== $length && 255 !== $length => \sprintf(isset($this->options($arguments)['fixed']) ? 'CHAR(%d)' : 'VARCHAR(%d)', self::int($length)),
            default => self::TYPES[$type],
        };
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : throw new \DomainException();
    }

    /** The SQL of a default value. */
    private function default(string $phpType, ?Expr $expr): ?string
    {
        if (null === $expr || $this->values->isNull($expr)) {
            return null;
        }
        [$class, $case] = $expr instanceof Expr\ClassConstFetch ? [(string) $this->getName($expr->class), (string) $this->getName($expr->name)] : ['', ''];
        $enum = $this->reflections->hasClass($class) && $this->reflections->getClass($class)->isEnum() ? $this->reflections->getClass($class) : null;
        $value = true === $enum?->hasEnumCase($case) ? $enum->getEnumCase($case)->getBackingValueType()?->getConstantScalarValues()[0] ?? null : $this->values->getValue($expr);

        return match (true) {
            'bool' === $phpType => (bool) $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) $value,
            !\is_string($value) => throw new \DomainException(),
            \in_array($phpType, ['int', 'float'], true) && is_numeric($value),
            \in_array(strtoupper($value), ['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME', 'NOW()'], true) => $value,
            default => "'".str_replace("'", "''", $value)."'",
        };
    }

    /**
     * @param Arguments $arguments
     *
     * @return Arguments the options of a column or an index, by name
     */
    private function options(array $arguments): array
    {
        $options = [];
        $array = $arguments['options'] ?? null;
        foreach ($array instanceof Expr\Array_ ? $array->items : [] as $item) {
            if (null !== $item->key && \is_string($name = $this->values->getValue($item->key))) {
                $options[$name] = $item->value;
            }
        }

        return $options;
    }

    /**
     * @param Attributes $orm
     *
     * @return list<Attribute>
     */
    private function embedded(string $name, Property|Param $property, array $orm): array
    {
        $arguments = $this->arguments($orm['Embedded'][0]);
        $prefix = $this->value($arguments, 'columnPrefix') ?? self::underscore($name).'_';
        $prefix = false === $prefix ? '' : $prefix;
        if (!\is_string($prefix) || ('' !== $prefix && !str_ends_with($prefix, '_'))) {
            throw new \DomainException(); // the prefix of Eyrie is a name, followed by an underscore
        }
        $this->changeType($property, $this->text($arguments, 'class'), true);

        return self::snake($name).'_' === $prefix ? [] : [$this->attribute(Column::class, ['name' => substr($prefix, 0, -1)])];
    }

    /**
     * @param Attributes $orm
     *
     * @return list<Attribute>
     */
    private function toOne(string $name, Property|Param $property, array $orm): array
    {
        $arguments = $this->arguments(($orm['ManyToOne'] ?? $orm['OneToOne'])[0]);
        if (isset($orm['JoinColumns']) || 1 < \count($orm['JoinColumn'] ?? [])) {
            throw new \DomainException(); // a composite key: its names are given by property of the other entity
        }
        $join = isset($orm['JoinColumn']) ? $this->arguments($orm['JoinColumn'][0]) : [];
        $column = $this->columnName($name, $orm);
        $comment = $this->text($this->options($join), 'comment');
        $options = [...self::snake($name).'_id' === $column ? [] : [$column], ...null === $comment ? [] : ['comment' => $comment]];
        $added = [] === $options ? [] : [$this->attribute(ForeignKey::class, $options)];
        if (!isset($orm['Id']) && (isset($orm['OneToOne']) || true === $this->value($join, 'unique'))) {
            $added[] = $this->attribute(Unique::class);
        }
        $this->changeType($property, $this->text($arguments, 'targetEntity'), !isset($orm['Id']) && false !== $this->value($join, 'nullable'));

        return $added;
    }

    /**
     * @param Attributes $orm
     *
     * @return list<Attribute>
     */
    private function referencedBy(Property|Param $property, array $orm): array
    {
        $arguments = $this->arguments(($orm['OneToMany'] ?? $orm['OneToOne'])[0]);
        $target = $this->text($arguments, 'targetEntity') ?? (isset($orm['OneToOne']) ? $this->typeName($property) : null) ?? throw new \DomainException();
        $attribute = $this->attribute(ReferencedBy::class, [
            self::className($arguments['targetEntity'] ?? null, $target),
            $this->text($arguments, 'mappedBy') ?? throw new \DomainException(),
            ...isset($orm['OneToMany']) ? $this->collection($orm, $orm['OneToMany'][0], $target) : [],
        ]);
        if (isset($orm['OneToMany'])) {
            $this->changeToList($property, $target, $this->indexType($arguments, $target));
        } else {
            $this->changeType($property, $target, true);
            if ($property->type instanceof Name) {
                $property->type = new NullableType($property->type); // no entity may refer to this one
            }
        }

        return [$attribute];
    }

    /**
     * @param Attributes $orm
     *
     * @return list<Attribute>
     */
    private function linkedBy(string $class, Property|Param $property, array $orm): array
    {
        $arguments = $this->arguments($orm['ManyToMany'][0]);
        $target = $this->text($arguments, 'targetEntity') ?? throw new \DomainException();
        $owner = $this->text($arguments, 'mappedBy');
        [$table, $column, $targetColumn] = null === $owner ? $this->link($class, $target, $orm) : $this->inverseLink($class, $target, $owner);
        $this->changeToList($property, $target, $this->indexType($arguments, $target));

        return [$this->attribute(LinkedBy::class, [
            self::className($arguments['targetEntity'] ?? null, $target),
            'table' => $table,
            ...self::snake(self::short($class)).'_id' === $column ? [] : ['column' => $column],
            ...self::snake(self::short($target)).'_id' === $targetColumn ? [] : ['targetColumn' => $targetColumn],
            ...$this->collection($orm, $orm['ManyToMany'][0], $target),
        ])];
    }

    /**
     * The order of a collection, from #[ORM\OrderBy], and its keys, from `indexBy`. The ones that Eyrie would refuse, such as
     * an association, stay in the attributes of Doctrine.
     *
     * @param Attributes $orm
     *
     * @return array<string, Expr|string>
     */
    private function collection(array $orm, Attribute $relation, string $target): array
    {
        $converted = [];
        $order = $orm['OrderBy'][0] ?? null;
        if (null !== $order) {
            $items = $this->order($this->arguments($order)['value'] ?? null, $target);
            [] === $items ? $order->setAttribute('kept', true) : $converted['orderBy'] = new Expr\Array_($items, ['kind' => Expr\Array_::KIND_SHORT]);
        }
        $arguments = $this->arguments($relation);
        $index = $this->text($arguments, 'indexBy');
        if (null !== $index) {
            null === $this->indexType($arguments, $target) ? $relation->setAttribute('left', ['indexBy']) : $converted['indexBy'] = $index;
        }

        return $converted;
    }

    /** @return list<ArrayItem> a SortDirection by property, empty when one of them has no equivalent */
    private function order(?Expr $value, string $target): array
    {
        $items = [];
        foreach ($value instanceof Expr\Array_ ? $value->items : [] as $item) {
            $property = null === $item->key ? null : $this->values->getValue($item->key);
            $direction = $item->value instanceof Expr\ClassConstFetch && $this->isName($item->value->class, 'SortDirection')
                ? $this->getName($item->value->name)
                : ['ASC' => 'Ascending', 'DESC' => 'Descending'][strtoupper(\is_string($text = $this->values->getValue($item->value)) ? $text : '')] ?? null;
            if (!\is_string($property) || null === $direction || null === $this->stored($target, $property)) {
                return [];
            }
            $items[] = new ArrayItem(new Expr\ClassConstFetch(new Name\FullyQualified('SortDirection'), $direction), new String_($property));
        }

        return $items;
    }

    /**
     * The type of the keys given by `indexBy`: null without it, or when Eyrie would refuse its property.
     *
     * @param Arguments $arguments of the relation
     */
    private function indexType(array $arguments, string $target): ?string
    {
        $index = $this->text($arguments, 'indexBy');
        $property = null === $index ? null : $this->stored($target, $index);
        if (null === $property) {
            return null;
        }
        $column = $this->attributes($property)['Column'][0] ?? null;
        if (null === $column ? $property->type instanceof NullableType : true === $this->value($this->arguments($column), 'nullable')) {
            return null;
        }
        $type = (string) $this->typeName($property);
        $enum = $this->reflections->hasClass($type) ? $this->reflections->getClass($type)->getBackedEnumType()?->describe(VerbosityLevel::typeOnly()) : null;

        return \in_array($type, ['int', 'string'], true) ? $type : $enum;
    }

    /** A property of an entity that is stored in a column of its table, by its name or its path in an embedded object. */
    private function stored(string $class, string $path): Property|Param|null
    {
        [$name, $rest] = [...explode('.', $path, 2), null];
        $node = $this->classes->resolveClassFromName($class);
        if (!$node instanceof Class_ && !$node instanceof Trait_) {
            return null;
        }
        $property = $this->properties($node)[$name] ?? null;
        if (null === $property) {
            $origins = array_merge($node instanceof Class_ && null !== $node->extends ? [$node->extends] : [], ...array_map(static fn (TraitUse $use) => $use->traits, $node->getTraitUses()));
            foreach ($origins as $origin) {
                $property ??= $this->stored((string) $this->getName($origin), $path);
            }

            return $property;
        }
        $orm = $this->attributes($property);
        $type = $this->typeName($property);
        if (null !== $rest) {
            return isset($orm['Embedded']) && null !== $type ? $this->stored($type, $rest) : null;
        }
        if ([] !== $orm) {
            return isset($orm['Column']) ? $property : null;
        }
        // converted already: Doctrine only sorts and indexes by a property that it maps
        $isRelation = null !== $type && $this->reflections->hasClass($type) && array_any(
            [Entity::class, self::ORM.'Entity'],
            fn (string $entity) => [] !== $this->reflections->getClass($type)->getNativeReflection()->getAttributes($entity),
        );

        return $isRelation || 'array' === $type || null !== $this->converted($property, NotMapped::class) ? null : $property;
    }

    /**
     * The link table of a many-to-many relation, with its columns for the entity that owns it, and for the other one.
     *
     * @param Attributes $orm
     *
     * @return array{string, string, string}
     */
    private function link(string $class, string $target, array $orm): array
    {
        $table = isset($orm['JoinTable']) ? $this->arguments($orm['JoinTable'][0]) : [];
        $names = [];
        foreach (['joinColumns' => 'JoinColumn', 'inverseJoinColumns' => 'InverseJoinColumn'] as $argument => $attribute) {
            $columns = $orm[$attribute] ?? match (true) {
                ($table[$argument] ?? null) instanceof Expr\Array_ => array_map(static fn (ArrayItem $item) => $item->value, $table[$argument]->items),
                default => isset($table[$argument]) ? [$table[$argument]] : [],
            };
            if (1 < \count($columns)) {
                throw new \DomainException();
            }
            $column = $columns[0] ?? null;
            $names[] = $column instanceof Attribute || $column instanceof Expr\New_ ? $this->name($this->arguments($column)) : null;
        }
        $self = $class === $target && [null, null] === $names;

        return [
            $this->name($table) ?? self::underscore($class).'_'.self::underscore($target),
            $names[0] ?? self::underscore($class).($self ? '_source' : '_id'),
            $names[1] ?? self::underscore($target).($self ? '_target' : '_id'),
        ];
    }

    /**
     * The same, from the other side: its entity may be converted already.
     *
     * @return array{string, string, string}
     */
    private function inverseLink(string $class, string $owner, string $name): array
    {
        $node = $this->classes->resolveClassFromName($owner);
        $property = $node instanceof Class_ ? $this->properties($node)[$name] ?? null : null;
        if (null === $property) {
            throw new \DomainException();
        }
        $orm = $this->attributes($property);
        if (isset($orm['ManyToMany'])) {
            [$table, $targetColumn, $column] = $this->link($owner, $class, $orm);

            return [$table, $column, $targetColumn];
        }
        $arguments = $this->arguments($this->converted($property, LinkedBy::class) ?? throw new \DomainException());

        return [
            $this->text($arguments, 'table') ?? throw new \DomainException(),
            $this->text($arguments, 'targetColumn') ?? self::snake(self::short($class)).'_id',
            $this->text($arguments, 'column') ?? self::snake(self::short($owner)).'_id',
        ];
    }

    /**
     * @param Attributes            $orm
     * @param array<string, string> $columns properties by column
     *
     * @return list<Attribute>
     */
    private function classAttributes(string $class, Class_|Trait_ $node, array $orm, array $columns, ?string $table): array
    {
        if (null === $table) {
            return isset($orm['Embeddable']) ? [$this->attribute(ValueObject::class)] : [];
        }
        $comment = isset($orm['Table']) ? $this->value($this->options($this->arguments($orm['Table'][0])), 'comment') : null;
        if (null !== $comment && !\is_string($comment)) {
            $orm['Table'][0]->setAttribute('left', ['comment']);
            $comment = null;
        }
        $added = [$this->attribute(Entity::class, [...self::snake(self::short($class)) === $table ? [] : ['table' => $table], ...null === $comment ? [] : ['comment' => $comment]])];
        foreach (['Index' => Index::class, 'UniqueConstraint' => Unique::class] as $type => $attribute) {
            foreach ($orm[$type] ?? [] as $index) {
                $converted = $this->index($index, $attribute, $columns);
                null === $converted ? $index->setAttribute('kept', true) : $added[] = $converted;
            }
        }

        return $added;
    }

    /**
     * @param class-string          $class
     * @param array<string, string> $columns properties by column
     */
    private function index(Attribute $index, string $class, array $columns): ?Attribute
    {
        try {
            $arguments = $this->arguments($index);
            $options = $this->options($arguments);
            $properties = $this->value($arguments, 'fields') ?? array_map(
                static fn (mixed $column) => \is_string($column) ? $columns[trim($column, '`')] ?? throw new \DomainException() : throw new \DomainException(),
                (array) $this->value($arguments, 'columns'),
            );
            if (!\is_array($properties) || [] === $properties || [] !== array_diff_key($options, ['where' => 1]) || null !== $this->value($arguments, 'flags')) {
                return null;
            }
            $where = $this->text($options, 'where');

            return $this->attribute($class, [...array_values($properties), ...null === $where ? [] : ['where' => $where]]);
        } catch (\DomainException) {
            return null;
        }
    }

    /**
     * Writes attributes in place of the ones of Doctrine, which keep the arguments without equivalent.
     *
     * @param list<Attribute> $added
     */
    private function replace(Class_|Trait_|Property|Param $node, array $added): bool
    {
        $groups = [];
        $changed = false;
        $custom = isset($this->attributes($node)['CustomIdGenerator']);
        $many = isset($this->attributes($node)['ManyToMany']);
        foreach ($node->attrGroups as $group) {
            $kept = [];
            foreach ($group->attrs as $attribute) {
                $name = (string) $this->getName($attribute->name);
                $converted = self::CONVERTED[str_starts_with($name, self::ORM) ? substr($name, \strlen(self::ORM)) : ''] ?? null;
                /** @var list<string> $left */
                $left = $attribute->getAttribute('left', []);
                if (null === $converted || true === $attribute->getAttribute('kept') || ($custom && self::ORM.'GeneratedValue' === $name)) {
                    $kept[] = $attribute;
                    continue;
                }
                foreach ($added as $new) {
                    $groups[] = new AttributeGroup([$new]);
                }
                $added = [];
                $count = \count($attribute->args);
                try {
                    $this->reduce($attribute, array_values(array_diff($many ? [...array_diff($converted, ['comment']), 'onDelete'] : $converted, $left)));
                } catch (\DomainException) {
                    $kept[] = $attribute;
                    continue;
                }
                $changed = $changed || 0 === $count || $count !== \count($attribute->args);
                if ([] !== $attribute->args) {
                    $kept[] = $attribute;
                }
            }
            if ([] !== $kept) {
                $group->attrs = $kept;
                $groups[] = $group;
            }
        }
        $first = $node->attrGroups[0] ?? null;
        if (null !== $first && [] !== $groups && [] === array_uintersect($groups, $node->attrGroups, static fn (AttributeGroup $a, AttributeGroup $b) => spl_object_id($a) <=> spl_object_id($b))) {
            // php-parser prints the whole class again when no group stays, without its empty lines
            $first->attrs = $groups[0]->attrs;
            $groups[0] = $first;
        }
        $node->attrGroups = $groups;

        return $changed;
    }

    /** @param list<string> $converted names of arguments */
    private function reduce(Attribute $attribute, array $converted): void
    {
        $arguments = $this->arguments($attribute);
        if (false === $this->value($arguments, 'insertable') && false === $this->value($arguments, 'updatable')) {
            array_push($converted, 'insertable', 'updatable'); // #[Generated]
        }
        $names = array_keys($arguments);
        $options = ['default', 'fixed', 'unsigned', 'jsonb', ...array_intersect($converted, ['comment'])];
        $left = [];
        foreach ($attribute->args as $i => $arg) {
            $name = $names[$i];
            $nullable = 'nullable' === $name && $this->values->isTrue($arg->value) ? $arg : $nullable ?? null;
            if ('options' === $name && $arg->value instanceof Expr\Array_) {
                $arg->value->items = array_values(array_filter($arg->value->items, fn (ArrayItem $item) => null === $item->key || !\in_array($this->values->getValue($item->key), $options, true)));
            }
            $isDefault = \array_key_exists($name, self::DEFAULTS) && $this->values->getValue($arg->value) === self::DEFAULTS[$name];
            if (!$isDefault && !\in_array($name, $converted, true) && !($arg->value instanceof Expr\Array_ && [] === $arg->value->items)) {
                $arg->name = new Identifier($name);
                $left[$name] = $arg;
            }
        }
        if ([] !== $left && isset($nullable)) {
            $left['nullable'] = $nullable; // what is left is read again by the next run
        }
        $attribute->args = array_values($left);
    }

    /** The type of a property, without null. */
    private function type(Property|Param $property): Identifier|Name|null
    {
        $type = $property->type instanceof NullableType ? $property->type->type : $property->type;
        if ($type instanceof UnionType) {
            $types = array_values(array_filter($type->types, static fn (Node $type) => !$type instanceof Identifier || 'null' !== $type->toLowerString()));
            $type = 1 === \count($types) ? $types[0] : null;
        }

        return $type instanceof Identifier || $type instanceof Name ? $type : null;
    }

    private function typeName(Property|Param $property): ?string
    {
        $type = $this->type($property);

        return null === $type ? null : $this->getName($type);
    }

    /**
     * Gives a property the class of its relation, and a type that can be null when its column can. The null of
     * `private ?string $name = null` often means that a required value is not set yet: such a property is left
     * uninitialized. The ones of the constructor keep their type, as its callers may give null.
     *
     * @param bool $nullable whether the column can be null
     */
    private function changeType(Property|Param $property, ?string $class, bool $nullable): void
    {
        $current = $this->type($property);
        if (null === $current && (null !== $property->type || null === $class)) {
            throw new \DomainException();
        }
        $type = null === $current || (null !== $class && !\in_array($this->getName($current), [$class, 'self'], true)) ? new Name\FullyQualified((string) $class) : $current;
        $canBeNull = null === $property->type ? $nullable : $property->type !== $current;
        if (!$nullable && $property instanceof Property) {
            $default = $property->props[0]->default;
            $property->props[0]->default = null !== $default && $this->values->isNull($default) ? null : $default;
            $canBeNull = false;
        }
        if ($type !== $current || $canBeNull !== ($property->type !== $current)) {
            $property->type = $canBeNull ? new NullableType($type) : $type;
        }
    }

    /** A collection of Doctrine becomes an array. */
    /** @param string|null $key the type of the keys of an indexed collection, null for a list */
    private function changeToList(Property|Param $property, string $target, ?string $key = null): void
    {
        $property->type = new Identifier('array');
        if ($property instanceof Param && $property->default instanceof Expr\New_) {
            $property->default = new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]);
        }
        $doc = $property->getDocComment();
        $list = null === $key ? 'list<' : "array<$key, ";
        $text = null === $doc
            ? '/** @var '.$list.self::short($target).'> */'
            : preg_replace(['/(?:[\w\\\\]+\[\]\|)?[\w\\\\]*Collection<(?:\s*[\w-]+\s*,)?\s*([\w\\\\]+)\s*>(?:\|[\w\\\\]+\[\])?/', '/[\w\\\\]*Collection\|([\w\\\\]+)\[\]|([\w\\\\]+)\[\]\|[\w\\\\]*Collection/'], [$list.'$1>', $list.'$1$2>'], $doc->getText());
        if ($property instanceof Property && $text !== $doc?->getText()) {
            $property->setDocComment(new Doc((string) $text));
        }
    }

    /**
     * `$this->orders = new ArrayCollection()` in the constructor, for the properties that are now arrays.
     *
     * @param array<string, Property|Param> $properties
     */
    private function emptyCollections(Class_|Trait_ $class, array $properties): void
    {
        foreach (new NodeFinder()->findInstanceOf($class->getMethod('__construct')->stmts ?? [], Expr\Assign::class) as $assign) {
            $property = $assign->var instanceof Expr\PropertyFetch && $this->isName($assign->var->var, 'this') ? $properties[$this->getName($assign->var->name) ?? ''] ?? null : null;
            if (null !== $property && $property->type instanceof Identifier && 'array' === $property->type->toString() && $assign->expr instanceof Expr\New_ && $this->isName($assign->expr->class, 'Doctrine\Common\Collections\ArrayCollection')) {
                $argument = $assign->expr->args[0] ?? null;
                $assign->expr = $argument instanceof Arg ? $argument->value : new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]);
            }
        }
    }

    /** @param array<int|string, mixed> $arguments */
    private function attribute(string $class, array $arguments = []): Attribute
    {
        $args = [];
        foreach ($arguments as $name => $value) {
            $expr = BuilderHelpers::normalizeValue($value); // @phpstan-ignore argument.type
            if ($expr instanceof String_ && str_contains($expr->value, "'")) {
                $expr->setAttribute('kind', String_::KIND_DOUBLE_QUOTED);
            }
            $args[] = new Arg($expr, name: \is_string($name) ? new Identifier($name) : null);
        }

        return new Attribute(new Name\FullyQualified($class), $args);
    }

    private static function className(?Expr $expr, string $class): Expr
    {
        return $expr instanceof Expr\ClassConstFetch ? $expr : new Expr\ClassConstFetch(new Name\FullyQualified($class), 'class');
    }

    private static function short(string $class): string
    {
        return substr($class, (int) strrpos('\\'.$class, '\\'));
    }

    /** The name that the `underscore` strategy of Doctrine gives, the one of its Symfony recipe. */
    private static function underscore(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', self::short($name)));
    }

    /** The name that Eyrie gives. */
    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
