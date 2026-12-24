<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/**
 * Another transaction locks rows that a query with `noWait: true` had to lock. PostgreSQL aborts the transaction,
 * MySQL and MariaDB do not: a nested transaction() lets it go on on all of them.
 */
final class LockNotAvailableException extends \PDOException implements EyrieException
{
    public function __construct(\PDOException $previous)
    {
        parent::__construct('Another transaction locks the rows: '.$previous->getMessage(), 0, $previous);
        $this->code = $previous->getCode();
        $this->errorInfo = $previous->errorInfo;
    }
}
