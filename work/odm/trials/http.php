<?php
$s = hrtime(true); $m = new MongoDB\Driver\Manager('mongodb://odm-mongo-9:27017/?replicaSet=rs0'); $m->executeCommand('spike', new MongoDB\Driver\Command(['ping' => 1])); printf("%.2f ms\n", (hrtime(true) - $s) / 1e6);
