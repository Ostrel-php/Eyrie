<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * A function or an operator of the database, written by the application.
 *
 * @internal
 */
final readonly class DatabaseFunction implements Node
{
    /**
     * @param string      $template the SQL, with the arguments as `{0}`, `{1}`
     * @param string|null $type     the PHP type of the result, null when it is kept as the database returns it
     * @param list<Node>  $args
     * @param string      $callable the PHP function, `Class::method` for a static method
     */
    public function __construct(public string $template, public ?string $type, public bool $nullable, public array $args, public string $callable)
    {
    }
}
