<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

/**
 * What a Selection reads: the documents of a collection, the elements of their lists, or groups.
 *
 * @phpstan-import-type Plan from MongoLanguage
 * @phpstan-import-type Context from MongoLanguage
 *
 * @internal
 */
final readonly class Source
{
    /**
     * @param list<array<string, mixed>> $stages  the ones that choose the documents
     * @param list<array<string, mixed>> $then    the ones that make the elements or the groups from them
     * @param Context|null               $context what the closures receive instead of a document
     * @param array<string, int>         $sort    the order of equal results
     * @param Plan|null                  $plan    how a result is built, null for a document
     * @param list<mixed>                $values  the captured ones that the plan uses
     */
    public function __construct(
        public array $stages = [],
        public array $then = [],
        public ?array $context = null,
        public array $sort = [],
        public ?array $plan = null,
        public array $values = [],
    ) {
    }
}
