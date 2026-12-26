<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ObjectManager;
use Eyrie\Exception\StaleEntityException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Replaces the exception of an entity that changed meanwhile, which the converted writes do not throw.
 *
 * @internal
 */
final readonly class Conflicts
{
    public function __construct(private Types $types)
    {
    }

    /** Once the code around is converted. */
    public function apply(Source $source): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($source->stmts, Stmt\TryCatch::class) as $try) {
            $isDoctrine = null !== $finder->findFirst($try->stmts, fn (Node $node) => $node instanceof Expr && $this->types->is($node, ObjectManager::class));
            foreach ($try->catches as $catch) {
                $types = [];
                foreach ($catch->types as $type) {
                    $isConflict = OptimisticLockException::class === Source::name($type);
                    array_push($types, ...$isConflict && !$isDoctrine ? [] : [$type], ...$isConflict ? [new Name\FullyQualified(StaleEntityException::class)] : []);
                }
                if ($types === $catch->types) {
                    continue;
                }
                [$catch->types, $source->isChanged] = [$types, true];
                if ($isDoctrine) {
                    continue;
                }
                foreach ($finder->findInstanceOf($catch->stmts, Expr\MethodCall::class) as $call) {
                    $parent = $call->getAttribute('parent');
                    if (!$call->var instanceof Expr\Variable || $call->var->name !== $catch->var?->name || !$call->name instanceof Identifier || 'getentity' !== $call->name->toLowerString() || !$parent instanceof Node) {
                        continue;
                    }
                    foreach ($parent->getSubNodeNames() as $name) {
                        if ($parent->{$name} === $call) {
                            $parent->{$name} = new Expr\PropertyFetch($call->var, 'entity');
                        }
                    }
                }
            }
        }
    }
}
