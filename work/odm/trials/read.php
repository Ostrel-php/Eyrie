<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
final class RL { public string $sku; public int $qty; public int $min; }
final class RO { public int $id; public string $email; public int $total; public ?int $discount; public int $customer; public array $tags; public array $lines; public DateTimeImmutable $at; }
final class UL implements MongoDB\BSON\Unserializable { public string $sku; public int $qty; public int $min; public function bsonUnserialize(array $d): void { $this->sku = $d['sku']; $this->qty = $d['qty']; $this->min = $d['min']; } }
final class UO implements MongoDB\BSON\Unserializable { public int $id; public string $email; public int $total; public ?int $discount; public int $customer; public array $tags; public array $lines; public DateTimeImmutable $at; public function bsonUnserialize(array $d): void { $this->id = $d['_id']; $this->email = $d['email']; $this->total = $d['total']; $this->discount = $d['discount'] ?? null; $this->customer = $d['customer']; $this->tags = $d['tags']; $this->lines = $d['lines']; $this->at = $d['at']->toDateTimeImmutable(); } }
$find = function (array $map, int $n, array $o = []) { $c = mongo()->executeQuery('spike.big', new MongoDB\Driver\Query([], ['limit' => $n] + $o)); $c->setTypeMap($map); return $c; };
$arrays = ['root' => 'array', 'document' => 'array', 'array' => 'array'];
$ro = new ReflectionClass(RO::class); $rl = new ReflectionClass(RL::class);
$line = Closure::bind(function (array $d) use ($rl): RL { $l = $rl->newInstanceWithoutConstructor(); $l->sku = $d['sku']; $l->qty = $d['qty']; $l->min = $d['min']; return $l; }, null, RL::class);
$order = Closure::bind(function (array $d) use ($ro, $line): RO { $o = $ro->newInstanceWithoutConstructor(); $o->id = $d['_id']; $o->email = $d['email']; $o->total = $d['total']; $o->discount = $d['discount'] ?? null; $o->customer = $d['customer']; $o->tags = $d['tags']; $l = []; foreach ($d['lines'] as $x) $l[] = $line($x); $o->lines = $l; $o->at = $d['at']->toDateTimeImmutable(); return $o; }, null, RO::class);
$b = function (string $l, callable $f) { $f(); $t = INF; for ($i = 0; $i < 7; ++$i) { $s = hrtime(true); $f(); $t = min($t, (hrtime(true) - $s) / 1e6); } printf("%-58s %.1f ms\n", $l, $t); };
echo "10,000 orders with their lines\n";
$b('arrays of the driver', function () use ($find, $arrays) { foreach ($find($arrays, 10000) as $d); });
$b('objects, from these arrays', function () use ($find, $arrays, $order) { $r = []; foreach ($find($arrays, 10000) as $d) $r[] = $order($d); });
$b('objects, created by the driver (bsonUnserialize)', function () use ($find) { $r = []; foreach ($find(['root' => UO::class, 'document' => 'array', 'array' => 'array', 'fieldPaths' => ['lines.$' => UL::class]], 10000) as $d) $r[] = $d; });
$b('two fields only', function () use ($find, $arrays) { foreach ($find($arrays, 10000, ['projection' => ['_id' => 0, 'email' => 1, 'total' => 1]]) as $d); });
$s = memory_get_usage(); memory_reset_peak_usage(); $n = 0; foreach ($find($arrays, 300000) as $d) { $order($d); ++$n; }
printf("foreach on %d orders: %.1f MB at most\n", $n, (memory_get_peak_usage() - $s) / 1e6);
