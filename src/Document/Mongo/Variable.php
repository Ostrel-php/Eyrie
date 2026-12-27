<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;

/**
 * What a parameter of a closure stands for.
 *
 * @phpstan-import-type Context from MongoLanguage
 *
 * @internal
 */
final readonly class Variable
{
    /**
     * @param DocumentMetadata|null $document the document that the query reads
     * @param FieldType|null        $element  or the type of an element of a list
     * @param int                   $frame    the parameters of one frame are read by the same condition: the ones of the query, or the element of an `$elemMatch`
     * @param string|null           $name     the variable that holds it in an expression, null for what is in the document at the root
     * @param string                $path     the field that holds it, empty for the whole document or variable
     * @param Context|null          $results  or the result of a group
     */
    public function __construct(
        public ?DocumentMetadata $document,
        public ?FieldType $element,
        public int $frame,
        public ?string $name = null,
        public string $path = '',
        public ?array $results = null,
    ) {
    }

    /** A field as an expression reads it. */
    public function reference(string $path): string
    {
        return null === $this->name ? '$'.$path : '$$'.$this->name.('' === $path ? '' : '.'.$path);
    }
}
