<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

/**
 * The name of a field, when it is not the one of the property: `#[StoredAs('created')] public DateTimeImmutable $createdAt`.
 *
 * @experimental the document mapper may change in a minor version
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class StoredAs
{
    /**
     * @param string $name the name of the field in the documents
     */
    public function __construct(public string $name)
    {
    }
}
