<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

/**
 * A class stored as a document of MongoDB. Its fields have the names of its properties, and its key is its property `id`,
 * or the one with #[PrimaryKey]. The attributes #[Index], #[Unique], #[Version], #[NotMapped], #[ReferencedBy], #[Tenant]
 * and #[SoftDelete] have the same meaning as on an entity.
 *
 * @experimental the document mapper may change in a minor version
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Document
{
    /**
     * @param string|null $collection the collection, by default the name of the class in snake case: `OrderLine` gives `order_line`
     */
    public function __construct(public ?string $collection = null)
    {
    }
}
