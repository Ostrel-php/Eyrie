<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
use MongoDB\Driver\{BulkWrite, Manager};
$err = function (callable $f): string { try { return 'ok '.json_encode($f()); } catch (Throwable $e) { return $e::class.' '.$e->getCode().' '.substr($e->getMessage(), 0, 140); } };
drop('sp'); insertAll('sp', (function () { for ($i = 1; $i <= 5000; ++$i) yield ['_id' => $i] + ($i % 2 ? ['email' => "u$i"] : []); })());
echo 'unique and sparse, 2500 documents without the field: ', $err(fn () => run(['createIndexes' => 'sp', 'indexes' => [['key' => ['email' => 1], 'name' => 'e', 'unique' => true, 'sparse' => true]]])[0]['ok']), "\n";
echo '  duplicate: ', $err(fn () => insertAll('sp', [['_id' => 9001, 'email' => 'u1']])), "\n";
foreach (['=' => ['email' => ['$eq' => 'u7']], 'in' => ['email' => ['$in' => ['u7', 'u9']]], 'prefix' => ['email' => new MongoDB\BSON\Regex('^u77')], 'null' => ['email' => ['$eq' => null]], '!=' => ['email' => ['$ne' => 'u7']]] as $k => $q) echo "  $k  ", plan('sp', $q), "\n";
echo '  sorted by it: ', count(aggregate('sp', [['$sort' => ['email' => 1]]])), " of 5000\n";
echo "-- null, not written: both read alike?\n";
drop('nl'); insertAll('nl', [['_id' => 1, 'x' => null], ['_id' => 2], ['_id' => 3, 'x' => 1]]);
foreach (['= null' => ['x' => ['$eq' => null]], '!= null' => ['x' => ['$ne' => null]], '!= 1' => ['x' => ['$ne' => 1]], 'in [null]' => ['x' => ['$in' => [null]]], 'not > 0' => ['$nor' => [['x' => ['$gt' => 0]]]]] as $k => $q) echo "  $k ", json_encode(array_column(aggregate('nl', [['$match' => $q], ['$sort' => ['_id' => 1]]]), '_id')), "\n";
echo '  groups: ', json_encode(aggregate('nl', [['$group' => ['_id' => '$x', 'n' => ['$sum' => 1]]], ['$sort' => ['_id' => 1]]])), ' with $ifNull: ', json_encode(aggregate('nl', [['$group' => ['_id' => ['$ifNull' => ['$x', null]], 'n' => ['$sum' => 1]]], ['$sort' => ['_id' => 1]]])), "\n";
echo "-- a new Manager with the same address\n";
for ($i = 0; $i < 3; ++$i) { $s = hrtime(true); $m = new Manager('mongodb://'.getenv('M').':27017/?replicaSet=rs0&x='.'' ); $m->executeCommand('spike', new MongoDB\Driver\Command(['ping' => 1])); printf("  %.2f ms\n", (hrtime(true) - $s) / 1e6); }
echo "-- server without replica set\n";
$alone = new Manager('mongodb://odm-mongo-alone:27017/?serverSelectionTimeoutMS=3000');
echo '  insert: ', $err(function () use ($alone) { $b = new BulkWrite(); $b->insert(['a' => 1]); return $alone->executeBulkWrite('spike.w', $b)->getInsertedCount(); }), "\n";
echo '  in a transaction: ', $err(function () use ($alone) { $s = $alone->startSession(); $s->startTransaction(); $b = new BulkWrite(); $b->insert(['a' => 1]); return $alone->executeBulkWrite('spike.w', $b, ['session' => $s])->getInsertedCount(); }), "\n";
