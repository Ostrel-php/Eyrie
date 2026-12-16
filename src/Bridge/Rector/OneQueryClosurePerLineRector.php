<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Rector;

use Eyrie\Closure\Warmer;
use Eyrie\Database;
use Eyrie\Groups;
use Eyrie\Query;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\PhpParser\Node\FileNode;
use Rector\Rector\AbstractRector;

/**
 * Writes a query with one call per line when the closures of several calls share a line, as OneQueryClosurePerLineFixer
 * does for PHP-CS-Fixer. Rector knows the types: only the queries of Eyrie are changed.
 */
final class OneQueryClosurePerLineRector extends AbstractRector
{
    public function getNodeTypes(): array
    {
        return [FileNode::class];
    }

    /** @param FileNode $node */
    public function refactor(Node $node): ?Node
    {
        $finder = new NodeFinder();
        $calls = $finder->findInstanceOf($node->stmts, MethodCall::class);
        $lines = $next = $nested = [];
        foreach ($calls as $call) {
            $next[spl_object_id($call->var)] = $call;
            $closure = isset($nested[spl_object_id($call)]) ? null : $this->closure($call);
            if (null === $closure) {
                continue;
            }
            $lines[$closure->getStartLine()][] = $call;
            // the closures inside the one of a query are a part of it
            foreach ($finder->findInstanceOf($call->args, MethodCall::class) as $inner) {
                $nested[spl_object_id($inner)] = true;
            }
        }

        $changed = false;
        foreach (array_merge(...array_filter($lines, static fn (array $calls) => 1 < \count($calls))) as $call) {
            // the calls after from(), or from this one, up to the end of the chain
            for ($first = $call; $first->var instanceof MethodCall && !$this->isName($first->var->name, 'from'); $first = $first->var) {
            }
            for ($call = $first->var instanceof MethodCall ? $first : $call; $call instanceof MethodCall; $call = $next[spl_object_id($call)] ?? null) {
                // Rector only breaks the line after another call
                if ($call->var instanceof Expr\CallLike && $call->name->getStartLine() === $call->var->getEndLine() && true !== $call->getAttribute(AttributeKey::NEWLINE_ON_FLUENT_CALL)) {
                    $call->setAttribute(AttributeKey::NEWLINE_ON_FLUENT_CALL, true);
                    $call->setAttribute(AttributeKey::ORIGINAL_NODE, null);
                    $changed = true;
                }
            }
        }

        return $changed ? $node : null;
    }

    /** The first closure of a call of Eyrie. */
    private function closure(MethodCall $call): ?Expr
    {
        if (!$call->name instanceof Node\Identifier || !isset(Warmer::OPERATORS[$call->name->toString()])) {
            return null;
        }
        $closure = array_find($call->args, static fn ($arg) => $arg instanceof Node\Arg && ($arg->value instanceof Expr\ArrowFunction || $arg->value instanceof Expr\Closure));

        return $closure instanceof Node\Arg && [] !== array_intersect([Query::class, Groups::class, Database::class], $this->getType($call->var)->getObjectClassNames()) ? $closure->value : null;
    }
}
