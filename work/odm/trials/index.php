<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
final class L { public string $sku; public int $qty; public int $min; } final class O { public int $id; public string $email; public int $total; public ?int $discount; public int $customer; public array $tags; public array $lines; public DateTimeImmutable $at; }
$N = 300000; mt_srand(1);
if (($argv[1] ?? '') === 'load') {
    drop('big'); drop('customers');
    insertAll('customers', (function () { for ($i = 1; $i <= 30000; ++$i) yield ['_id' => $i, 'name' => "C$i", 'country' => ['FR', 'IT', 'DE', 'ES'][$i % 4].($i % 25)]; })());
    insertAll('big', (function () use ($N) { for ($i = 1; $i <= $N; ++$i) { $l = []; for ($j = mt_rand(1, 4); $j; --$j) $l[] = ['sku' => 'S'.mt_rand(1, 5000), 'qty' => mt_rand(1, 100), 'min' => mt_rand(1, 100)]; yield ['_id' => $i, 'email' => "u$i@x.org", 'total' => mt_rand(1, 100000), 'discount' => mt_rand(0, 1) ? null : mt_rand(1, 50), 'customer' => mt_rand(1, 30000), 'tags' => ['t'.mt_rand(1, 2000)], 'lines' => $l, 'at' => new MongoDB\BSON\UTCDateTime(1767225600000 + $i * 60000)]; } })());
    run(['createIndexes' => 'big', 'indexes' => [['key' => ['email' => 1], 'name' => 'email'], ['key' => ['total' => 1], 'name' => 'total'], ['key' => ['tags' => 1], 'name' => 'tags'], ['key' => ['customer' => 1], 'name' => 'customer'], ['key' => ['lines.sku' => 1, 'lines.qty' => 1], 'name' => 'lines']]]);
    run(['createIndexes' => 'customers', 'indexes' => [['key' => ['country' => 1], 'name' => 'country']]]);
}
$n = 50;
$t = [
    'range' => fn (O $o) => $o->total > 500 && $o->total < 600,
    'prefix' => fn (O $o) => str_starts_with($o->email, 'u2999'),
    'list' => fn (O $o) => in_array('t7', $o->tags, true),
    'lines' => fn (O $o) => array_any($o->lines, fn (L $l) => $l->sku === 'S7' && $l->qty > $n),
    'mixed' => fn (O $o) => array_any($o->lines, fn (L $l) => $l->sku === 'S7') && $o->total > $o->discount,
    'two fields inside' => fn (O $o) => array_any($o->lines, fn (L $l) => $l->sku === 'S7' && $l->qty > $l->min)];
foreach ($t as $k => $c) {
    [$node, $v] = tree($c); $m = new Mql($v);
    echo str_pad($k, 18), 'translated: ', plan('big', $m->match($node)), "\n", str_pad('', 18), 'all $expr:  ', plan('big', ['$expr' => $m->e($node)]), "\n";
}
$ms = function (callable $f): string { $f(); $b = INF; for ($i = 0; $i < 3; ++$i) { $s = hrtime(true); $r = $f(); $b = min($b, (hrtime(true) - $s) / 1e6); } return sprintf('%.1f ms, %s', $b, $r); };
echo "-- orders of the customers of a country (1200 customers of 30000)\n";
echo '$lookup then $match:              ', $ms(fn () => count(aggregate('big', [['$lookup' => ['from' => 'customers', 'localField' => 'customer', 'foreignField' => '_id', 'as' => 'c']], ['$match' => ['c.country' => 'FR0']], ['$project' => ['_id' => 1]]]))), "\n";
echo 'two queries, keys in $in:         ', $ms(fn () => count(aggregate('big', [['$match' => ['customer' => ['$in' => array_column(aggregate('customers', [['$match' => ['country' => 'FR0']], ['$project' => ['_id' => 1]]]), '_id')]]], ['$project' => ['_id' => 1]]]))), "\n";
echo "-- 1000 orders with their customer\n";
echo '$lookup:                          ', $ms(fn () => count(aggregate('big', [['$limit' => 1000], ['$lookup' => ['from' => 'customers', 'localField' => 'customer', 'foreignField' => '_id', 'as' => 'c']]]))), "\n";
echo 'second query:                     ', $ms(function () { $o = aggregate('big', [['$limit' => 1000]]); $c = array_column(aggregate('customers', [['$match' => ['_id' => ['$in' => array_values(array_unique(array_column($o, 'customer')))]]]]), null, '_id'); return count($o); }), "\n";
echo "-- order with null\n";
echo 'by total, native:                 ', $ms(fn () => count(aggregate('big', [['$sort' => ['total' => 1]], ['$limit' => 20]]))), "\n";
echo 'by total, null last (computed):   ', $ms(fn () => count(aggregate('big', [['$set' => ['__n' => ['$lte' => ['$total', null]]]], ['$sort' => ['__n' => 1, 'total' => 1]], ['$limit' => 20]]))), "\n";
echo "-- find or aggregate, one document by key\n";
$q = fn () => (function () { for ($i = 1; $i <= 1000; ++$i) { $c = mongo()->executeQuery('spike.big', new MongoDB\Driver\Query(['_id' => $i])); $c->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']); $c->toArray(); } return 1000; })();
echo 'find:                             ', $ms($q), "\n";
echo 'aggregate:                        ', $ms(fn () => (function () { for ($i = 1; $i <= 1000; ++$i) aggregate('big', [['$match' => ['_id' => $i]]]); return 1000; })()), "\n";
