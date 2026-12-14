<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Bench\Doctrine;

use Doctrine\ORM\Mapping as ORM;

/** The same table as App\Country, mapped for Doctrine. */
#[ORM\Entity]
#[ORM\Table(name: 'countries')]
class Country
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public int $id;

    #[ORM\Column]
    public string $code;

    #[ORM\Column]
    public string $name;
}
