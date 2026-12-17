<?php
require __DIR__.'/lib.php';
$uri = 'mongodb://odm-mongo-keep:27017/?replicaSet=rs0'.getenv('OPT');
$m = new MongoDB\Driver\Manager($uri);
$go = function (string $l) use ($m) { $s = hrtime(true); try { $b = new MongoDB\Driver\BulkWrite(); $b->insert(['at' => $l]); $m->executeBulkWrite('spike.lost', $b); printf("%s: ok, %.0f ms\n", $l, (hrtime(true) - $s) / 1e6); } catch (Throwable $e) { printf("%s: %s, %.0f ms\n", $l, $e::class, (hrtime(true) - $s) / 1e6); } };
$go('before'); touch('/flag/ready'); while (!is_file('/flag/restarted')) { usleep(20000); clearstatcache(); } $go('after the restart'); $go('next');
