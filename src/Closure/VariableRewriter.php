<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * In a value computed in PHP, `$x` becomes `$__v['x']`. The variables of the closures nested in it keep their names:
 * `array_map(fn(User $x) => $x->id, $users)` only reads `$users`.
 *
 * @internal
 */
final class VariableRewriter extends NodeVisitorAbstract
{
    /** @var list<array{node: Expr\ArrowFunction|Expr\Closure, names: list<string>}> the closures around the current node */
    private array $closures = [];

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Param || $node instanceof Node\ClosureUse) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }
        if ($node instanceof Expr\ArrowFunction || $node instanceof Expr\Closure) {
            $names = $node instanceof Expr\ArrowFunction ? $node->params : $node->uses;
            $this->closures[] = ['node' => $node, 'names' => array_values(array_map(static fn (Node\Param|Node\ClosureUse $n) => $n->var instanceof Expr\Variable && \is_string($n->var->name) ? $n->var->name : '', $names))];
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Expr\ArrowFunction || $node instanceof Expr\Closure) {
            array_pop($this->closures);
            if ($node instanceof Expr\Closure) {
                $captured = array_filter($node->uses, fn (Node\ClosureUse $use) => \is_string($use->var->name) && $this->isCaptured($use->var->name));
                $node->uses = [...array_values(array_udiff($node->uses, $captured, static fn (object $a, object $b) => spl_object_id($a) <=> spl_object_id($b))), ...([] === $captured ? [] : [new Node\ClosureUse(new Expr\Variable('__v'))])];
            }

            return $node;
        }

        return $node instanceof Expr\Variable && \is_string($node->name) && 'this' !== $node->name && $this->isCaptured($node->name)
            ? new Expr\ArrayDimFetch(new Expr\Variable('__v'), new Node\Scalar\String_($node->name))
            : null;
    }

    /** Whether a name is a variable captured by the closure of the query, from the closures around the current node. */
    private function isCaptured(string $name): bool
    {
        foreach (array_reverse($this->closures) as ['node' => $closure, 'names' => $names]) {
            // an arrow function reads everything but its parameters around it, a closure only what it uses
            if ($closure instanceof Expr\ArrowFunction === \in_array($name, $names, true)) {
                return false;
            }
        }

        return true;
    }
}
