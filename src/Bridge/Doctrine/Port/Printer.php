<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node\Expr;
use PhpParser\PrettyPrinter\Standard;

/**
 * Prints the generated queries with one call on each line: two closures of a query cannot be on the same one.
 *
 * @internal
 */
final class Printer extends Standard
{
    /** The attribute of a call that starts a line. */
    public const string LINE = 'eyrie_line';

    protected function pExpr_MethodCall(Expr\MethodCall $node): string
    {
        if (true !== $node->getAttribute(self::LINE)) {
            return parent::pExpr_MethodCall($node);
        }
        $receiver = $this->pDereferenceLhs($node->var);
        $this->indent();
        $isLong = 1 < \count($node->args) && [] !== array_filter($node->args, static fn ($arg) => $arg instanceof \PhpParser\Node\Arg && $arg->value instanceof Expr\ArrowFunction);
        $call = $this->nl.'->'.$this->pObjectProperty($node->name).'('.($isLong ? $this->pCommaSeparatedMultiline($node->args, true).$this->nl : $this->pMaybeMultiline($node->args)).')';
        $this->outdent();

        return $receiver.$call;
    }

    protected function pExpr_Array(Expr\Array_ $node): string
    {
        return true === $node->getAttribute(self::LINE) ? '['.$this->pCommaSeparatedMultiline($node->items, true).$this->nl.']' : parent::pExpr_Array($node);
    }

    protected function pComments(array $comments): string
    {
        return (string) preg_replace('/[ \t]+$/m', '', parent::pComments($comments));
    }

    /** Chooses the calls of a generated query that start a line. */
    public static function layout(Expr $query): Expr
    {
        $calls = [];
        for ($call = $query; $call instanceof Expr\MethodCall; $call = $call->var) {
            $calls[] = $call;
        }
        // the first call reads the table, or changes the variable of the query
        array_pop($calls);
        if (1 < \count($calls)) {
            foreach ($calls as $call) {
                $call->setAttribute(self::LINE, true);
            }
        }

        return $query;
    }
}
