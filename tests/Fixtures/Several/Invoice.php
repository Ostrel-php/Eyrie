<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Several;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Version;

/** The tenant is a part of its key, and of the one of its client: they share its column. */
#[Entity(table: 'invoices')]
#[Index('billing.city', 'number')]
final class Invoice
{
    #[Version]
    public private(set) int $version;
    /** @var list<Payment> */
    #[ReferencedBy(Payment::class, 'invoice')]
    public array $payments;
    #[ReferencedBy(Reminder::class, 'invoice')]
    public ?Reminder $reminder;

    public function __construct(
        #[PrimaryKey]
        public private(set) Tenant $tenant,
        #[PrimaryKey]
        public private(set) int $number,
        public Money $total,
        public Address $billing,
        public ?Address $shipping = null,
        #[Column(name: '')]
        public ?Price $price = null,
        #[ForeignKey(['tenant' => 'tenant_id', 'code' => 'client_code'])]
        public ?Client $client = null,
    ) {
    }
}
