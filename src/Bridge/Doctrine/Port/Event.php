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
 * Something that a function does with an entity.
 *
 * @internal
 */
final readonly class Event
{
    /**
     * @param Path|null   $path     the entity, null for a flush()
     * @param string|null $property the property that is read or written, Path::ANY when it is not known
     * @param Value|null  $value    what is added to a collection, or removed from it
     * @param string|null $via      the method of the project that does it, null when the function does it itself
     * @param int|null    $flag     the parameter that decides whether a flush() is done
     */
    public function __construct(
        public Act $act,
        public Stmt $stmt,
        public Expr $expr,
        public ?Path $path = null,
        public ?string $property = null,
        public ?Value $value = null,
        public ?string $via = null,
        public ?int $flag = null,
    ) {
    }

    public function key(): string
    {
        return $this->act->name.':'.$this->path?->key().':'.$this->property.':'.spl_object_id($this->expr).':'.$this->via;
    }
}
