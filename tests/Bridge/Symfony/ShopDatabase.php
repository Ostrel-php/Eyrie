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
final class ShopDatabase
{
    /** Given by a test instead of the shop. */
    public ?Database $given = null;

    public function __construct(private readonly Database $db, private readonly RequestStack $requests)
    {
    }

    public function get(): Database
    {
        return $this->given ?? $this->db->forTenant($this->requests->getCurrentRequest()?->query->getInt('shop') ?? 0);
    }
}
