<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** A misuse of Eyrie, to fix in the code: a query without its tenant, a lock outside of a transaction, an unknown relation. */
final class LogicException extends \LogicException implements EyrieException
{
}
