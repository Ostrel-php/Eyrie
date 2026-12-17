<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
use MongoDB\Driver\BulkWrite;
$try = function (string $l, callable $f) { try { echo str_pad($l, 60), json_encode($f(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), "\n"; } catch (Throwable $e) { echo str_pad($l, 60), $e::class, ' ', substr($e->getMessage(), 0, 120), "\n"; } };
drop('e'); insertAll('e', [['_id' => 1, 'tags' => array_filter(['go', 'php'], fn ($t) => 'go' !== $t), 'price' => '12.50'], ['_id' => 2, 'tags' => ['php'], 'price' => '3.10']]);
$try('tags after array_filter() in PHP, as stored', fn () => aggregate('e', [['$project' => ['t' => ['$type' => '$tags']]]]));
$try("in_array('php', tags) finds", fn () => array_column(aggregate('e', [['$match' => ['tags' => ['$elemMatch' => ['$eq' => 'php']]]]]), '_id'));
$try('sum of a price stored as a text', fn () => aggregate('e', [['$group' => ['_id' => null, 's' => ['$sum' => '$price']]]])[0]['s']);
$try('invalid UTF-8', fn () => insertAll('e', [['_id' => 3, 'name' => "\xff"]]));
$try('keys with a dot or a dollar in a free array', function () { insertAll('e', [['_id' => 4, 'o' => ['a.b' => 1, '$c' => 2]]]); $b = new BulkWrite(); $b->update(['_id' => 4], ['$set' => ['o' => ['x.y' => 3, '$z' => 4]]]); mongo()->executeBulkWrite('spike.e', $b); return aggregate('e', [['$match' => ['_id' => 4]]]); });
$try('float 5.0, big int', function () { insertAll('e', [['_id' => 5, 'f' => 5.0, 'i' => PHP_INT_MAX]]); return aggregate('e', [['$match' => ['_id' => 5]]]); });
drop('fresh'); $try('collection created by an insert in a transaction', function () { $s = mongo()->startSession(); $s->startTransaction(); $b = new BulkWrite(); $b->insert(['_id' => 1]); mongo()->executeBulkWrite('spike.fresh', $b, ['session' => $s]); $s->commitTransaction(); return aggregate('fresh', []); });
$try('add to a list without loading it', function () { run(['update' => 'e', 'updates' => [['q' => ['_id' => 2], 'u' => [['$set' => ['tags' => ['$concatArrays' => ['$tags', ['$literal' => ['new', '$x']]]]]]]]]]); return aggregate('e', [['$match' => ['_id' => 2]]])[0]['tags']; });
$try('id given by the driver', function () { $b = new BulkWrite(); $id = $b->insert(['a' => 1]); return [$id::class, (string) $id]; });
$try('version of the server, from the handshake', fn () => run(['buildInfo' => 1], 'admin')[0]['version']);
