<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Where an entity, or a list of them, comes from in a function.
 *
 * @internal
 */
final class Root
{
    /** The variable that holds it. */
    public ?string $variable = null;
    /** The statement that gives it to its variable, null for a parameter. */
    public ?Stmt $stmt = null;
    /** @var list<Path> what the code gave to the variable, from this function or from another one */
    public array $sources = [];
    /** @var list<Path> the same for its elements */
    public array $items = [];
    /** @var array<string, Value> what the code gave to its properties, when it created it */
    public array $assigned = [];

    /**
     * @param class-string|null $class    the entity, null when it is not known
     * @param string            $function the function that it belongs to, as in Project::$methods
     * @param int|null          $position the one of a parameter
     * @param Expr|null         $expr     what creates or loads it
     */
    public function __construct(public readonly Origin $origin, public readonly ?string $class, public readonly string $function, public readonly ?int $position = null, public readonly ?Expr $expr = null)
    {
    }
}
