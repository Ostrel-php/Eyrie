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
    /** @param \PDOException|null $previous the error of the deadlock, null for a statement sent after it */
    public function __construct(string $message, ?\PDOException $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->code = $previous?->getCode() ?? '40001';
        $this->errorInfo = $previous?->errorInfo;
    }
}
