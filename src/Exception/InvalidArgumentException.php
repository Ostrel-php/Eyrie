<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** A value refused by Eyrie: an operator, a driver, a page size or a key that it does not accept. */
final class InvalidArgumentException extends \InvalidArgumentException implements EyrieException
{
}
