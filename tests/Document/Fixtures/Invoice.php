<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Fixtures;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\Unique;

/** A document that not every query sees. */
#[Document(collection: 'invoices')]
#[Unique('team', 'number')]
final class Invoice
{
    #[Tenant]
    public Team $team;
    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    /** @var list<Invoice> */
    #[ListOf(self::class)]
    public array $related = [];
    public ?Invoice $corrects = null;

    public function __construct(public int $id, public string $number, public string $region = 'eu', public ?int $amount = null)
    {
    }
}
