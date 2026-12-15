<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/**
 * Cancels a transaction that was only run to ask PostgreSQL what its statements would do.
 *
 * @internal
 */
final class Rollback extends \Exception
{
}
