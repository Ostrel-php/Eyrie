<?php

declare(strict_types=1);

// FrankenPHP worker mode: boot once, then a request loop.
const EYRIE_WORKER = true;
$handler = require dirname(__DIR__) . '/app/bootstrap.php';

while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
