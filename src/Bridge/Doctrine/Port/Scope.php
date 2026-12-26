<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Twig\Node\ModuleNode;

/**
 * What is known of a template while it is read.
 *
 * @internal
 */
final class Scope
{
    /** @var array<string, true> the blocks that were read where they are */
    public array $blocks = [];
    /** @var array<string, true> the blocks and the macros being read */
    public array $called = [];
    /** @var array<string, string> the templates of the macros, by variable */
    public array $imports = [];
    /** Whether a block uses parent(). */
    public bool $isParentRead = false;

    public function __construct(public readonly ModuleNode $module, public readonly string $name)
    {
    }
}
