<?php
foreach (['odm-mongo-8', 'odm-mongo-9', 'odm-mongo-alone'] as $h) {
    $m = new MongoDB\Driver\Manager("mongodb://$h:27017/"); $p = new MongoDB\Driver\ReadPreference('primary');
    $m->selectServer($p); $s = hrtime(true); $i = $m->selectServer($p)->getInfo(); $t = (hrtime(true) - $s) / 1e3;
    printf("%s: maxWireVersion %s, setName %s, %.0f microseconds\n", $h, $i['maxWireVersion'] ?? '?', $i['setName'] ?? 'none', $t);
}
