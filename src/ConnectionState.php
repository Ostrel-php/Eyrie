<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

/**
 * The state of a connection, shared by a Database and its filtered copies: a transaction opened by one is the one of all.
 *
 * @internal
 */
final class ConnectionState
{
    public ?\PDO $pdo = null;
    public float $lastUsed;
    /** A statement failed: the connection may be lost. */
    public bool $suspect = false;
    /** Depth of the running transaction() calls. */
    public int $depth = 0;
    /** MySQL or MariaDB cancelled the whole transaction after a deadlock: a statement run before its end would be saved alone. */
    public bool $isCancelled = false;
    /** Number of cursors opened by batches(): each one has its name. */
    public int $cursors = 0;

    public function __construct()
    {
        $this->lastUsed = microtime(true);
    }
}
