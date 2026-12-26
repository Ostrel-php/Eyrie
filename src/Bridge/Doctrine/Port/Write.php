<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * What a flush() writes.
 *
 * @internal
 */
final class Write
{
    /** @var array<string, list<Arg>> the entities by list: inserted, updated, saved or deleted */
    private array $arguments = [];
    public bool $isTracked = false;
    /** The variable of the `Eyrie\Tracker`. */
    public ?string $tracker = null;
    /** @var list<array{Expr, class-string, string, string|null}> the entity, its class, its many-to-many property and the variable of its previous value */
    public array $links = [];
    /** @var list<Stmt> the calls of link() and unlink() for the collections that a getter gives */
    public array $linked = [];
    /** @var array<string, array<string, class-string>> the class by many-to-many property, by list of entities */
    public array $lists = [];
    /** @var array<string, true> the lists to empty once they are written */
    public array $reset = [];
    /** @var array<string, list<Expr>> the entities inserted with a saved one, by its variable */
    public array $related = [];
    /** @var array<string, list<Arg>> the entities inserted when a saved one exists, by its variable */
    public array $added = [];
    /** @var array<string, true> */
    public array $notes = [];

    /**
     * @param list<Arg>   $arguments
     * @param string|null $parent    the variable of a saved entity, whose insertion already has them
     */
    public function add(string $list, array $arguments, ?string $parent = null): void
    {
        if (null !== $parent) {
            foreach ($arguments as $argument) {
                $this->added[$parent][] = $argument;
            }

            return;
        }
        foreach ($arguments as $argument) {
            if (!array_any($this->arguments[$list] ?? [], static fn (Arg $known) => $known->unpack && $argument->unpack && $known->value instanceof Expr\Variable && $argument->value instanceof Expr\Variable && $known->value->name === $argument->value->name)) {
                $this->arguments[$list][] = $argument;
            }
        }
    }

    /** @return list<Arg> */
    public function args(string $list): array
    {
        return $this->arguments[$list] ?? [];
    }

    public function isEmpty(): bool
    {
        return [] === $this->arguments && !$this->isTracked && [] === $this->links && [] === $this->linked;
    }
}
