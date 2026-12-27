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
 * @internal
 */
final readonly class Variable
{
    /**
     * @param DocumentMetadata|null $document the document that the query reads
     * @param FieldType|null        $element  or the type of an element of a list
     * @param int                   $frame    the parameters of one frame are read by the same condition: the ones of the query, or the element of an `$elemMatch`
     * @param string|null           $name     the variable that holds it in an expression, null for the document at the root
     */
    public function __construct(
        public ?DocumentMetadata $document,
        public ?FieldType $element,
        public int $frame,
        public ?string $name = null,
    ) {
    }

    /** A field as an expression reads it. */
    public function reference(string $path): string
    {
        return null === $this->name ? '$'.$path : '$$'.$this->name.('' === $path ? '' : '.'.$path);
    }
}
