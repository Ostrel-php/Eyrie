<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Where a statement is: the blocks around it, up to its function or its closure.
 *
 * @internal
 */
final readonly class Place
{
    /** @param list<array{Node, Stmt}> $levels each block, with the statement that is in it, the outermost first */
    private function __construct(public array $levels)
    {
    }

    public static function of(Stmt $stmt): self
    {
        $levels = [];
        for ($node = $stmt;; $node = $parent) {
            $parent = $node->getAttribute('parent');
            if (!$parent instanceof Node) {
                break;
            }
            if ($node instanceof Stmt && !$node instanceof Stmt\Else_ && !$node instanceof Stmt\ElseIf_ && !$node instanceof Stmt\Case_ && !$node instanceof Stmt\Catch_ && !$node instanceof Stmt\Finally_) {
                array_unshift($levels, [$parent, $node]);
            }
            if ($parent instanceof Stmt\ClassMethod || $parent instanceof Stmt\Function_ || $parent instanceof Expr\Closure) {
                break;
            }
        }

        return new self($levels);
    }

    public function block(): Node
    {
        return $this->levels[\count($this->levels) - 1][0];
    }

    /** The statement of a block that is or that holds this one. */
    public function in(Node $block): ?Stmt
    {
        foreach ($this->levels as [$own, $stmt]) {
            if ($own === $block) {
                return $stmt;
            }
        }

        return null;
    }

    public function loop(): ?Stmt
    {
        $loop = null;
        foreach ($this->levels as [, $stmt]) {
            $loop = $stmt !== $this->levels[\count($this->levels) - 1][1] && ($stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\For_ || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_) ? $stmt : $loop;
        }

        return $loop;
    }

    /** The smallest block that holds all of them, null when a closure is between them. */
    public static function shared(self $first, self ...$others): ?Node
    {
        foreach (array_reverse($first->levels) as [$block]) {
            if (array_all($others, static fn (self $other) => null !== $other->in($block))) {
                return $block;
            }
        }

        return null;
    }
}
