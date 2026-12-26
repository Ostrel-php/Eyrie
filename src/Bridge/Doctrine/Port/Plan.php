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
use PhpParser\NodeFinder;

/**
 * The changes of a function: nothing is written before the whole project is read.
 *
 * @internal
 */
final class Plan
{
    /** @var \SplObjectStorage<Node, Expr|list<Stmt>> what replaces a node: a list for a statement, empty to remove it */
    public \SplObjectStorage $replaced;
    /** @var list<array{Stmt, string}> what is left as it was, with the reason */
    public array $failures = [];
    /** @var list<array{list<Stmt>, list<string>}> the statements that change together, with what is to check */
    public array $changes = [];
    /** What the function returns, when it is a query builder. */
    public ?Builder $returned = null;
    /** @var array<string, true> the methods whose query builder is still needed */
    public array $needs = [];
    /** @var list<Node> what has to receive a database */
    public array $holders = [];

    public function __construct()
    {
        $this->replaced = new \SplObjectStorage();
    }

    /** Removes the variables that only gave a manager or a repository to the code that is converted. */
    public function forget(Stmt\ClassMethod|Stmt\Function_ $function, Project $project): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($function->stmts ?? [], Stmt\Expression::class) as $stmt) {
            $assign = $stmt->expr;
            $variable = $assign instanceof Expr\Assign ? $assign->var : null;
            if (!$assign instanceof Expr\Assign || !$variable instanceof Expr\Variable || !($project->access->isManager($assign->expr) || $project->access->isRepository($assign->expr))) {
                continue;
            }
            $reads = $finder->find($function->stmts ?? [], static fn (Node $node) => $node instanceof Expr\Variable && $node !== $variable && $node->name === $variable->name);
            $around = array_map($this->changedAround(...), $reads);
            if ([] !== $around && !\in_array(null, $around, true)) {
                $this->replaced[$stmt] = [];
                $this->changes[] = [[$stmt, $around[0]], []];
            }
        }
    }

    /** The statement of the converted code that a node is in. */
    private function changedAround(Node $node): ?Stmt
    {
        $isChanged = false;
        for (; $node instanceof Node; $node = $node->getAttribute('parent')) {
            $isChanged = $isChanged || isset($this->replaced[$node]);
            if ($node instanceof Stmt) {
                return $isChanged ? $node : null;
            }
        }

        return null;
    }
}
