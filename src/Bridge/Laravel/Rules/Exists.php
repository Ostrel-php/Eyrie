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
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An entity has this value: `'category' => ['required', new Exists(Category::class, 'id')]`. The message is the one of the
 * rule `exists` of Laravel.
 */
final readonly class Exists implements ValidationRule
{
    /**
     * Given to the validator of Laravel, in the rules of an attribute.
     *
     * @param class-string                $class    the entity, or the document
     * @param string                      $property the property holding the value
     * @param Database|DocumentStore|null $db       the database of the request, such as the one of a tenant: the one of the container by default
     */
    public function __construct(private string $class, private string $property, private Database|DocumentStore|null $db = null)
    {
    }

    /** @internal called by Laravel */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $value = Entities::value($this->class, $this->property, $value);
        $db = $this->db ?? Container::getInstance()->make(DocumentMetadata::isDocument($this->class) ? DocumentStore::class : Database::class);
        if (null === $value || [] === Entities::find($db, $db->from($this->class), [$this->property => $value])) {
            $fail('validation.exists')->translate();
        }
    }
}
