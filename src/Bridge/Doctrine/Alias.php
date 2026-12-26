<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\Phase2OptimizableConditional;
use PhpParser\Node\Expr;

/**
 * An alias of a DQL query. The root, a joined collection and a joined class have their own closure: the others are a path
 * from one of them.
 *
 * @internal
 */
final class Alias
{
    /** @var list<self> */
    public array $children = [];
    /** @var list<\Closure(): Expr> what its closure checks */
    public array $conditions = [];
    /** Whether the query only keeps the rows without any entity of this collection. */
    public bool $isAbsent = false;
    public bool $isSelected = false;
    /** Whether one part of an OR reads this collection: the query then keeps some of its entities, depending on the row. */
    public bool $isSplit = false;

    /**
     * @param ClassMetadata<object>                  $entity
     * @param Node|Phase2OptimizableConditional|null $with   the condition of its join
     */
    public function __construct(
        public readonly string $name,
        public readonly string $variable,
        public readonly ClassMetadata $entity,
        public readonly ?self $parent = null,
        public readonly ?string $association = null,
        public readonly bool $isInner = false,
        public readonly Node|Phase2OptimizableConditional|null $with = null,
    ) {
        if (null !== $parent) {
            $parent->children[] = $this;
        }
    }

    public function hasClosure(): bool
    {
        return null === $this->parent || null === $this->association || $this->parent->entity->isCollectionValuedAssociation($this->association);
    }

    /** The alias whose closure reads this one. */
    public function owner(): self
    {
        return $this->hasClosure() || null === $this->parent ? $this : $this->parent->owner();
    }

    /** @return list<self> the closures around this one, itself first, without the one of the root */
    public function closures(): array
    {
        $owner = $this->owner();

        return null === $owner->parent ? [] : [$owner, ...$owner->parent->closures()];
    }

    public function path(): Expr
    {
        return $this->hasClosure() || null === $this->parent || null === $this->association ? new Expr\Variable($this->variable) : $this->parent->read($this->association);
    }

    /** Reads a property of the entity, or one of its value objects. */
    public function read(string $property): Expr
    {
        $value = $this->path();
        foreach (explode('.', $property) as $i => $name) {
            $value = 0 === $i && $this->isOptional() ? new Expr\NullsafePropertyFetch($value, $name) : new Expr\PropertyFetch($value, $name);
        }

        return $value;
    }

    /** Whether the type of the path accepts null. */
    public function isOptional(): bool
    {
        return !$this->hasClosure() && null !== $this->parent && null !== $this->association
            && ($this->parent->isOptional() || self::isNullable($this->parent->entity, $this->association));
    }

    /** Whether a row can be without this entity: an inner join leaves these rows out. */
    public function isMissing(): bool
    {
        return !$this->isInner && $this->isOptional();
    }

    /** @param ClassMetadata<object> $entity */
    public static function isNullable(ClassMetadata $entity, string $association): bool
    {
        $mapping = $entity->getAssociationMapping($association);

        return !$mapping instanceof ToOneOwningSideMapping || (!$entity->isIdentifier($association) && array_any($mapping->joinColumns, static fn ($column) => false !== $column->nullable));
    }
}
