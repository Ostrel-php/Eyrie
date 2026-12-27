<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/**
 * Another transaction of MongoDB changed the same document: the whole transaction is cancelled, and can be run again from
 * its beginning. The documents that it changed in PHP keep their new values: load them again.
 */
final class WriteConflictException extends \RuntimeException implements EyrieException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Another transaction changed the same document, and MongoDB cancelled this one: run it again from its beginning', 0, $previous);
    }
}
