<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// FrankenPHP worker mode: boot once, then a request loop.
const EYRIE_WORKER = true;
/** @var Closure(): void $handler */
$handler = require dirname(__DIR__).'/app/bootstrap.php';

while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
