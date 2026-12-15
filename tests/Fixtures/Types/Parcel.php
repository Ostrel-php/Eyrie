<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Types;

use Carbon\CarbonImmutable;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\ValueObject;
use Eyrie\Tests\Fixtures\Email;
use Eyrie\Tests\Fixtures\Money;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/** Every type of property that is not a scalar. */
#[Entity(table: 'parcels')]
final class Parcel
{
    /** @var list<Stop> */
    #[ReferencedBy(Stop::class, 'parcel')]
    public array $stops;

    /**
     * @param array<string, mixed> $options
     * @param list<string>|null    $tags
     */
    public function __construct(
        #[Column(type: 'uuid')]
        public private(set) Uuid $id,
        public Money $price,
        #[ValueObject(from: '__construct', to: 'value')]
        public Email $contact,
        #[ValueObject(to: 'toRfc4122')]
        #[Column(type: 'uuid')]
        public Ulid $code,
        public array $options,
        public ?array $tags,
        public \DateTime $sentAt,
        public ?CarbonImmutable $receivedAt = null,
    ) {
    }
}
