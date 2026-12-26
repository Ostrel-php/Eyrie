<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Compares the entities by their primary keys: Doctrine gives the same object for the same row, and each query of Eyrie its
 * own.
 *
 * @internal
 */
final readonly class Comparisons
{
    public function __construct(private Project $project, private Flow $flow)
    {
    }

    public function plan(Source $source): Plan
    {
        $plan = new Plan();
        foreach (new NodeFinder()->findInstanceOf($source->stmts, Expr::class) as $expr) {
            $stmt = Access::around($expr, Stmt::class);
            if (null === $stmt) {
                continue;
            }
            try {
                $new = match (true) {
                    $expr instanceof BinaryOp\Identical, $expr instanceof BinaryOp\Equal => $this->compared($expr, false),
                    $expr instanceof BinaryOp\NotIdentical, $expr instanceof BinaryOp\NotEqual => $this->compared($expr, true),
                    $expr instanceof Expr\FuncCall => $this->searched($expr),
                    default => null,
                };
            } catch (NotConvertible $e) {
                $plan->failures[] = [$stmt, $e->getMessage()];
                continue;
            }
            if (null !== $new) {
                $plan->replaced[$expr] = $new;
                if (!$this->isInEntity($expr)) {
                    $plan->changes[] = [[$stmt], []];
                }
            }
        }

        return $plan;
    }

    private function compared(BinaryOp $expr, bool $isNot): ?Expr
    {
        [$left, $right] = [$this->entity($expr->left), $this->entity($expr->right)];
        if (null === $left || null === $right) {
            $other = $this->project->types->classes(null === $left ? $expr->left : $expr->right);
            $entity = $left ?? $right;
            if (null !== $entity && array_any($other, static fn (string $class) => is_a($entity, $class, true))) {
                throw new NotConvertible('two queries give two objects for the same row: compare the primary keys');
            }

            return null;
        }
        if (!is_a($left, $right, true) && !is_a($right, $left, true)) {
            return null;
        }
        if ($this->isInEntity($expr)) {
            $same = $this->same($expr->left, $expr->right, $left);

            return $isNot ? new Expr\BooleanNot($same) : $same;
        }
        $id = $this->id($left);
        $sides = [$expr->left, $expr->right];
        $isSaved = fn (Expr $side) => $this->flow->isLoaded($side) || !$this->project->doctrine->getClassMetadata($left)->usesIdGenerator();
        // null is not a new entity, and `?? null` would mix them
        $isExact = array_any($sides, fn (Expr $side) => $isSaved($side) && !$this->project->types->isNullable($side));
        if (!$isExact && !array_all($sides, $isSaved)) {
            $same = $this->same($expr->left, $expr->right, $left);

            return $isNot ? new Expr\BooleanNot($same) : $same;
        }
        $keys = array_map(fn (Expr $side) => match (true) {
            !$isSaved($side) => new BinaryOp\Coalesce(new Expr\PropertyFetch($side, $id), new Expr\ConstFetch(new Name('null'))),
            $this->project->types->isNullable($side) => new Expr\NullsafePropertyFetch($side, $id),
            default => new Expr\PropertyFetch($side, $id),
        }, $sides);

        return $isNot ? new BinaryOp\NotIdentical(...$keys) : new BinaryOp\Identical(...$keys);
    }

    private function searched(Expr\FuncCall $call): ?Expr
    {
        $name = $call->name instanceof Name ? $call->name->toLowerString() : '';
        [$element, $list] = [$call->args[0] ?? null, $call->args[1] ?? null];
        $class = $element instanceof Arg ? $this->entity($element->value) : null;
        if (!\in_array($name, ['in_array', 'array_search'], true) || null === $class || !$list instanceof Arg) {
            return null;
        }
        if ('array_search' === $name) {
            throw new NotConvertible('two queries give two objects for the same row: compare the primary keys');
        }

        return $this->contains($list->value, $element->value) ?? null;
    }

    /** Whether a list has an entity, or null when the element is not one. */
    public function contains(Expr $list, Expr $element): ?Expr
    {
        $class = $this->entity($element);

        return null === $class ? null : new Expr\FuncCall(new Name('array_any'), [new Arg($list), new Arg($this->each($element, $class, false))]);
    }

    /** The closure that leaves an entity out of a list, or null when the element is not one. */
    public function others(Expr $element): ?Expr
    {
        $class = $this->entity($element);

        return null === $class ? null : $this->each($element, $class, true);
    }

    /** @param class-string $class */
    private function each(Expr $element, string $class, bool $isNot): Expr
    {
        $item = new Expr\Variable('item');
        $same = $this->same($item, $element, $class);
        $isThis = null !== new NodeFinder()->findFirst([$element], static fn ($node) => $node instanceof Expr\Variable && 'this' === $node->name);

        return new Expr\ArrowFunction(['static' => !$isThis, 'params' => [new Param($item, type: new Name\FullyQualified($class))], 'expr' => $isNot ? new Expr\BooleanNot($same) : $same]);
    }

    /**
     * Two entities that may not be in the database yet, without a primary key.
     *
     * @param class-string $class
     */
    private function same(Expr $a, Expr $b, string $class): Expr
    {
        $id = $this->id($class);
        $keys = static fn () => [new Expr\PropertyFetch(Context::copy($a), $id), new Expr\PropertyFetch(Context::copy($b), $id)];
        $isSame = new BinaryOp\Identical(...$keys());
        if (!$this->project->doctrine->getClassMetadata($class)->usesIdGenerator()) {
            return $isSame;
        }

        return new BinaryOp\BooleanOr(new BinaryOp\Identical($a, $b), new BinaryOp\BooleanAnd(new Expr\Isset_($keys()), $isSame));
    }

    /** @param class-string $class */
    private function id(string $class): string
    {
        $metadata = $this->project->doctrine->getClassMetadata($class);
        $id = $metadata->getIdentifierFieldNames();
        if (1 !== \count($id) || $metadata->hasAssociation($id[0])) {
            throw new NotConvertible('two queries give two objects for the same row: compare the primary keys');
        }

        return $id[0];
    }

    /** @return class-string|null */
    private function entity(Expr $expr): ?string
    {
        $classes = $this->project->types->classes($expr);

        return 1 === \count($classes) && class_exists($classes[0]) && $this->project->isEntity($classes[0]) ? $classes[0] : null;
    }

    private function isInEntity(Expr $expr): bool
    {
        $class = Access::nameOf(Access::around($expr, Stmt\ClassLike::class));

        return null !== $class && $this->project->isEntity($class);
    }
}
