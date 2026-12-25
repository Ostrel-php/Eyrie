<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel\Rules;

use Eyrie\Bridge\Entities;
use Eyrie\Database;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * No entity has this value yet: `'email' => ['required', new Unique(User::class, 'email')]`. The message is the one of the
 * rule `unique` of Laravel. A `#[Unique]` is still needed in the database, as two requests can run this check at the same time.
 */
final readonly class Unique implements ValidationRule
{
    /**
     * Given to the validator of Laravel, in the rules of an attribute.
     *
     * @param class-string  $class    the entity
     * @param string        $property the property holding the value
     * @param object|null   $ignore   the entity being updated, which may keep its value
     * @param Database|null $db       the database of the request, such as the one of a tenant: the one of the container by default
     */
    public function __construct(private string $class, private string $property, private ?object $ignore = null, private ?Database $db = null)
    {
    }

    /** @internal called by Laravel */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $value = Entities::value($this->class, $this->property, $value);
        if (null === $value) {
            return; // no row holds it
        }
        $db = $this->db ?? Container::getInstance()->make(Database::class);
        if ([] !== Entities::others(Entities::find($db, $this->class, [$this->property => $value], 2), $this->ignore, $db)) {
            $fail('validation.unique')->translate();
        }
    }
}
