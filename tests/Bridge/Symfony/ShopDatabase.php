<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Database;
use Symfony\Component\HttpFoundation\RequestStack;

/** The database of the request, for the shop named by its query string. */
final readonly class ShopDatabase
{
    public function __construct(private Database $db, private RequestStack $requests)
    {
    }

    public function get(): Database
    {
        return $this->db->forTenant($this->requests->getCurrentRequest()?->query->getInt('shop') ?? 0);
    }
}
