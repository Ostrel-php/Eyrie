<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Eyrie\Bridge\Doctrine\Context;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The properties of the entities that are null until they have a value, though their column cannot be: the rule that converts
 * them leaves them uninitialized instead. Their getters still give null, and their setters still accept it.
 *
 * @internal
 */
final readonly class Entities
{
    public function __construct(private Project $project)
    {
    }

    public function plan(Source $source): Plan
    {
        $plan = new Plan();
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($source->stmts, Stmt\Class_::class) as $class) {
            $name = (string) Access::nameOf($class);
            [$columns, $relations] = class_exists($name) && $this->project->isEntity($name) ? $this->required($name) : [[], []];
            foreach ([] === $columns && [] === $relations ? [] : $class->getMethods() as $method) {
                foreach ($finder->findInstanceOf($method->stmts ?? [], Expr\PropertyFetch::class) as $read) {
                    $property = $read->var instanceof Expr\Variable && 'this' === $read->var->name && $read->name instanceof Identifier ? $read->name->toString() : null;
                    $parent = $read->getAttribute('parent');
                    if (isset($columns[$property]) && $this->isNullRead($parent, $method)) {
                        $plan->replaced[$read] = new BinaryOp\Coalesce(new Expr\PropertyFetch(new Expr\Variable('this'), (string) $property), $parent instanceof Expr\Cast\String_ ? new Node\Scalar\String_('') : new Expr\ConstFetch(new Name('null')));
                    }
                    $stmt = $parent instanceof Expr\Assign && $parent->var === $read ? $parent->getAttribute('parent') : null;
                    if (isset(($columns + $relations)[$property]) && $stmt instanceof Stmt\Expression && $parent->expr instanceof Expr\Variable && $this->project->types->isNullable($parent->expr)) {
                        $isNull = new BinaryOp\Identical(new Expr\ConstFetch(new Name('null')), Context::copy($parent->expr));
                        $plan->replaced[$stmt] = [new Stmt\If_($isNull, ['stmts' => [new Stmt\Unset_([Context::copy($read)])], 'else' => new Stmt\Else_([new Stmt\Expression(Context::copy($parent))])])];
                    }
                }
            }
        }

        return $plan;
    }

    /** Whether the code expects null from a property. */
    private function isNullRead(mixed $parent, Stmt\ClassMethod $method): bool
    {
        $isNull = static fn (Expr $expr) => $expr instanceof Expr\ConstFetch && 'null' === $expr->name->toLowerString();

        return match (true) {
            $parent instanceof Stmt\Return_ => $method->returnType instanceof Node\NullableType,
            $parent instanceof BinaryOp\Identical, $parent instanceof BinaryOp\NotIdentical, $parent instanceof BinaryOp\Equal, $parent instanceof BinaryOp\NotEqual => $isNull($parent->left) || $isNull($parent->right),
            default => $parent instanceof Expr\Cast\String_ || $parent instanceof Expr\BooleanNot,
        };
    }

    /**
     * The properties that can hold null, whose columns cannot.
     *
     * @param class-string $class
     *
     * @return array{array<string, true>, array<string, true>} the columns, then the relations
     */
    private function required(string $class): array
    {
        $metadata = $this->project->doctrine->getClassMetadata($class);
        $isNullable = static fn (string $property) => new \ReflectionProperty($class, $property)->getType()?->allowsNull() ?? false;
        $columns = $relations = [];
        foreach ($metadata->fieldMappings as $property => $mapping) {
            if (!str_contains($property, '.') && true !== $mapping->nullable && $isNullable($property)) {
                $columns[$property] = true;
            }
        }
        foreach ($metadata->associationMappings as $property => $mapping) {
            if ($mapping instanceof ToOneOwningSideMapping && array_all($mapping->joinColumns, static fn ($column) => false === $column->nullable) && $isNullable($property)) {
                $relations[$property] = true;
            }
        }

        return [$columns, $relations];
    }
}
