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
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Gives the database to the methods of the project that received the entity manager as an argument.
 *
 * @internal
 */
final readonly class Arguments
{
    public function __construct(private Project $project)
    {
    }

    /** @param list<Plan> $plans what is converted so far */
    public function plan(array $plans): Plan
    {
        $plan = new Plan();
        $done = [];
        do {
            $count = \count($done);
            foreach ($this->project->access->used as $param) {
                $method = $param instanceof Param ? $param->getAttribute('parent') : null;
                if (!$param instanceof Param || !$method instanceof Stmt\ClassMethod || isset($done[spl_object_id($param)])) {
                    continue;
                }
                $done[spl_object_id($param)] = true;
                foreach ($this->project->calls($method) as $call) {
                    $this->give($plan, $call, $method, $param);
                }
            }
        } while ($count !== \count($done));
        foreach ($this->project->access->used as $param) {
            $method = $param instanceof Param ? $param->getAttribute('parent') : null;
            if ($param instanceof Param && $method instanceof Stmt\ClassMethod && $this->isRead($method, $param, [...$plans, $plan])) {
                foreach ($this->project->calls($method) as $call) {
                    $plan->failures[] = [self::statement($call), $method->name->toString().'() receives the entity manager and the database: give it both'];
                }
            }
        }

        return $plan;
    }

    private function give(Plan $plan, Expr $call, Stmt\ClassMethod $method, Param $param): void
    {
        $position = array_search($param, $method->params, true);
        $name = $param->var instanceof Expr\Variable ? $param->var->name : null;
        $args = $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall || $call instanceof Expr\New_ ? $call->args : [];
        foreach ($args as $i => $arg) {
            if (!$arg instanceof Arg || (null === $arg->name ? $i !== $position : $arg->name->toString() !== $name)) {
                continue;
            }
            try {
                $plan->replaced[$arg->value] = Context::copy($this->project->access->database($arg->value));
                $this->project->access->use($this->project->access->found());
                if (null !== $arg->name && $param->isPromoted()) {
                    $plan->failures[] = [self::statement($call), "the argument \"$name\" has another name"];
                }
            } catch (NotConvertible $e) {
                $plan->failures[] = [self::statement($call), $method->name->toString().'() receives the database: '.$e->getMessage()];
            }
        }
    }

    /** @param list<Plan> $plans */
    private function isRead(Stmt\ClassMethod $method, Param $param, array $plans): bool
    {
        $name = $param->var instanceof Expr\Variable ? $param->var->name : null;
        foreach (new NodeFinder()->find($method->stmts ?? [], static fn (Node $node) => $node instanceof Expr\Variable && $node->name === $name) as $read) {
            for ($node = $read; $node instanceof Node && $node !== $method && !array_any($plans, static fn (Plan $plan) => isset($plan->replaced[$node])); $node = $node->getAttribute('parent')) {
            }
            if ($node === $method) {
                return true;
            }
        }

        return false;
    }

    private static function statement(Expr $expr): Stmt
    {
        return Access::around($expr, Stmt::class) ?? throw new \LogicException('An expression is in a statement');
    }
}
