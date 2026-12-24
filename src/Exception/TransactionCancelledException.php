<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** MySQL or MariaDB cancelled the whole transaction after a deadlock: run it again from its beginning. */
final class TransactionCancelledException extends \PDOException implements EyrieException
{
}
