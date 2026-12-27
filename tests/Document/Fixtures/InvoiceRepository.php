<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\DocumentStore;
use Eyrie\FindsEntities;

final class InvoiceRepository
{
    /** @use FindsEntities<Invoice> */
    use FindsEntities;

    private const string ENTITY = Invoice::class;

    public function __construct(private readonly DocumentStore $db)
    {
    }
}
