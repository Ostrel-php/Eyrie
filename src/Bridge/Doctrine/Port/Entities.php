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
use PhpParser\Node\Arg;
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
                    if (isset($columns[$property]) && self::isNullRead($read, $parent, $method)) {
                        $plan->replaced[$read] = new BinaryOp\Coalesce(new Expr\PropertyFetch(new Expr\Variable('this'), (string) $property), $parent instanceof Expr\Cast\String_ || $parent instanceof BinaryOp\Concat ? new Node\Scalar\String_('') : new Expr\ConstFetch(new Name('null')));
                    } elseif (isset($columns[$property]) && self::isNullChanged($read, $parent)) {
                        $plan->failures[] = [Access::around($read, Stmt::class) ?? $method, "\"$property\" has no value on a new entity, and no longer null: check this code"];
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

    /** Whether null, read from a property, does not stop the code. */
    private static function isNullRead(Expr\PropertyFetch $read, mixed $parent, Stmt\ClassMethod $method): bool
    {
        return match (true) {
            $parent instanceof Stmt\Return_ => self::acceptsNull($method->returnType),
            $parent instanceof Expr\MethodCall, $parent instanceof Expr\PropertyFetch => false, // of the property itself
            $parent instanceof Expr\Assign => $parent->expr === $read,
            $parent instanceof BinaryOp\Coalesce => $parent->right === $read,
            $parent instanceof Expr\ArrayDimFetch => $parent->dim === $read,
            $parent instanceof Arg => !self::isReference($parent),
            $parent instanceof Expr\NullsafeMethodCall, $parent instanceof Expr\NullsafePropertyFetch, $parent instanceof BinaryOp, $parent instanceof Expr\BooleanNot, $parent instanceof Expr\Ternary, $parent instanceof Expr\Match_, $parent instanceof Expr\Cast,
            $parent instanceof Expr\Instanceof_, $parent instanceof Expr\ArrowFunction, $parent instanceof Node\MatchArm, $parent instanceof Stmt\If_, $parent instanceof Stmt\ElseIf_, $parent instanceof Stmt\While_, $parent instanceof Stmt\Switch_ => true,
            $parent instanceof Node\ArrayItem => !$parent->byRef,
            default => false,
        };
    }

    /** Whether the code changes null into a value, or puts it in a text. */
    private static function isNullChanged(Expr\PropertyFetch $read, mixed $parent): bool
    {
        return match (true) {
            $parent instanceof Expr\AssignOp => !$parent instanceof Expr\AssignOp\Coalesce || $parent->expr === $read,
            $parent instanceof Expr\ArrayDimFetch => $parent->var === $read,
            default => $parent instanceof Expr\PreInc || $parent instanceof Expr\PostInc || $parent instanceof Expr\PreDec || $parent instanceof Expr\PostDec || $parent instanceof Node\Scalar\InterpolatedString,
        };
    }

    private static function acceptsNull(?Node $type): bool
    {
        return match (true) {
            null === $type, $type instanceof Node\NullableType => true,
            $type instanceof Node\UnionType => array_any($type->types, self::acceptsNull(...)),
            $type instanceof Identifier => \in_array($type->toLowerString(), ['null', 'mixed'], true),
            default => false,
        };
    }

    /** Whether a function of PHP receives an argument by reference, such as sort(). */
    private static function isReference(Arg $arg): bool
    {
        $call = $arg->getAttribute('parent');
        $name = $call instanceof Expr\FuncCall && $call->name instanceof Name ? $call->name->toString() : '';
        $position = $call instanceof Expr\FuncCall ? array_search($arg, $call->args, true) : false;

        return \function_exists($name) && \is_int($position) && true === (new \ReflectionFunction($name)->getParameters()[$position] ?? null)?->isPassedByReference();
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
