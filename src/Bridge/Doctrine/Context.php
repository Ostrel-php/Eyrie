<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * What a query shares with its subqueries.
 *
 * @internal
 */
final class Context
{
    /** @var array<string, true> */
    public array $notes = [];
    /** @var array<string, true> the variables that a closure cannot redefine */
    private array $variables = ['this' => true];
    /** @var array<string, true> the ones of the code */
    private readonly array $used;

    /** @param array<array-key, Parameter> $parameters */
    public function __construct(
        public readonly EntityManagerInterface $doctrine,
        private readonly Expr $database,
        private readonly array $parameters,
        public readonly bool $isPostgres,
    ) {
        foreach ([$database, ...array_map(static fn (Parameter $p) => $p->value, array_values($parameters))] as $value) {
            foreach (new NodeFinder()->findInstanceOf([$value], Expr\Variable::class) as $variable) {
                if (\is_string($variable->name)) {
                    $this->variables[$variable->name] = true;
                }
            }
        }
        $this->used = $this->variables;
    }

    /** Forgets the names given to the closures. */
    public function restarted(): self
    {
        $this->variables = $this->used;

        return $this;
    }

    public function note(string $note): void
    {
        $this->notes[$note] = true;
    }

    public function parameter(string $name): Parameter
    {
        return $this->parameters[$name] ?? throw new NotConvertible("the value of the parameter \"$name\" is not found");
    }

    public function database(): Expr
    {
        return self::copy($this->database);
    }

    /** A name for the parameter of a closure, which hides no variable of the code. */
    public function variable(string $name, string $other): string
    {
        $free = isset($this->variables[$name]) ? $other : $name;
        for ($i = 2; isset($this->variables[$free]); ++$i) {
            $free = $other.$i;
        }
        $this->variables[$free] = true;

        return $free;
    }

    /** A node cannot be at two places of the code. */
    public static function copy(Expr $value): Expr
    {
        $cloning = new class extends NodeVisitorAbstract {
            public function enterNode(Node $node): Node
            {
                $copy = clone $node;
                // the node of the file: the printer looks for what changed since
                $copy->hasAttribute('origNode') || -1 === $node->getStartFilePos() || $copy->setAttribute('origNode', $node);

                return $copy;
            }
        };
        $copy = new NodeTraverser($cloning)->traverse([$value])[0];

        return $copy instanceof Expr ? $copy : throw new \LogicException('The copy of an expression is an expression');
    }
}
