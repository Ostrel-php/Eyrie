<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
enum Status: string { case Open = 'open'; case Paid = 'paid'; }
final class Line { public function __construct(public string $sku, public int $qty, public int $min, public ?string $comment = null, public array $marks = []) {} }
final class City { public function __construct(public string $city, public ?string $zip = null) {} }
final class Order { public function __construct(public int $id, public string $number, public ?string $note, public int $total, public ?int $discount, public bool $paid, public Status $status, public DateTimeImmutable $at, public City $address, public array $tags, /** @var list<Line> */ public array $lines) {} }

mt_srand(3);
$pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];
$orders = [];
for ($i = 1; $i <= 600; ++$i) {
    $lines = [];
    for ($j = mt_rand(0, 4); $j > 0; --$j) $lines[] = new Line($pick(['A', 'B', 'C', '$total', 'É']), mt_rand(1, 6), mt_rand(1, 6), $pick([null, 'fragile', '']), $pick([[], [1], [1, 2], [5, 9]]));
    $orders[] = new Order($i, 'N'.$i, $pick([null, '', 'ada', 'Ada', 'été', 'ÉTÉ', 'a.c', 'abc', "x\ny", '$number', '100%', 'a_c', "l'eau", 'z#z', 'a\\b']), mt_rand(-5, 20), $pick([null, 0, 1, 5, 10]), (bool) mt_rand(0, 1), $pick(Status::cases()), new DateTimeImmutable('2026-01-01 00:00:00.123456')->modify('+'.mt_rand(0, 400).' hours'), new City($pick(['Paris', 'Lyon']), $pick([null, '75001', '69000'])), $pick([[], ['php'], ['php', 'sql'], ['go', 'été'], ['$x']]), $lines);
}
// null properties are half of the time left out of the document: a missing field reads as null
$doc = function (object $o) use (&$doc): array {
    $d = [];
    foreach (get_object_vars($o) as $k => $v) {
        if (null === $v && mt_rand(0, 1)) continue;
        $v = is_array($v) ? array_map(fn ($x) => is_object($x) ? $doc($x) : $x, $v) : (is_object($v) && !$v instanceof DateTimeInterface && !$v instanceof BackedEnum ? $doc($v) : Mql::bson($v));
        $d['id' === $k ? '_id' : $k] = $v;
    }
    return $d;
};
drop('orders');
insertAll('orders', array_map($doc, $orders));
// dates are stored with milliseconds: what would be read back
foreach ($orders as $o) $o->at = Mql::bson($o->at)->toDateTimeImmutable();

$null = null; $n = 5; $ada = 'ada'; $at = new DateTimeImmutable('2026-01-08'); $inject = ['$ne' => '']; $dollar = '$number'; $skus = ['A', 'B']; $mixed = ['ada', null];
$tests = [
    'eq' => fn (Order $o) => $o->note === $ada,
    'eq null value' => fn (Order $o) => $o->note === $null,
    'neq nullable' => fn (Order $o) => $o->note !== 'ada',
    'neq null' => fn (Order $o) => $o->note !== null,
    'not eq' => fn (Order $o) => !($o->note === $ada),
    'range' => fn (Order $o) => $o->total > $n && $o->total <= 12,
    'reversed' => fn (Order $o) => 5 < $o->total,
    'bool' => fn (Order $o) => $o->paid,
    'not bool' => fn (Order $o) => !$o->paid || $o->total === 3,
    'enum' => fn (Order $o) => $o->status === Status::Paid,
    'date' => fn (Order $o) => $o->at >= $at,
    'embedded' => fn (Order $o) => $o->address->city === 'Paris' && $o->address->zip === null,
    'embedded neq' => fn (Order $o) => $o->address->zip !== '75001',
    'in' => fn (Order $o) => in_array($o->note, ['ada', 'été'], true),
    'in with null' => fn (Order $o) => in_array($o->note, $mixed, true),
    'not in with null' => fn (Order $o) => !in_array($o->note, $mixed, true),
    'in empty' => fn (Order $o) => in_array($o->note, [], true),
    'list contains' => fn (Order $o) => in_array('php', $o->tags, true),
    'list contains null' => fn (Order $o) => in_array($null, $o->tags, true),
    'not list contains' => fn (Order $o) => !in_array('php', $o->tags, true),
    'list contains dollar' => fn (Order $o) => in_array('$x', $o->tags, true),
    'starts' => fn (Order $o) => str_starts_with($o->note ?? '', 'a') ,
    'contains dot' => fn (Order $o) => $o->note !== null && str_contains($o->note, 'a.c'),
    'contains special' => fn (Order $o) => $o->note !== null && (str_contains($o->note, '%') || str_contains($o->note, '#') || str_contains($o->note, '\\') || str_contains($o->note, "'")),
    'ends newline' => fn (Order $o) => $o->note !== null && str_ends_with($o->note, 'y'),
    'ends x before newline' => fn (Order $o) => $o->note !== null && str_ends_with($o->note, 'x'),
    'dollar value' => fn (Order $o) => $o->note === $dollar,
    'dollar value in expr' => fn (Order $o) => $o->note.'' === $dollar && $o->note !== null,
    'any' => fn (Order $o) => array_any($o->lines, fn (Line $l) => $l->sku === 'A' && $l->qty > 3),
    'any with slots' => fn (Order $o) => array_any($o->lines, fn (Line $l) => in_array($l->sku, $skus, true) && $l->comment === $null),
    'any not' => fn (Order $o) => array_any($o->lines, fn (Line $l) => !($l->qty > 3) || $l->comment !== 'fragile'),
    'not any' => fn (Order $o) => !array_any($o->lines, fn (Line $l) => $l->qty > 4),
    'all' => fn (Order $o) => array_all($o->lines, fn (Line $l) => $l->qty > 2),
    'any two fields' => fn (Order $o) => array_any($o->lines, fn (Line $l) => $l->qty > $l->min),
    'any outer field' => fn (Order $o) => array_any($o->lines, fn (Line $l) => $l->qty === $o->total),
    'any nested' => fn (Order $o) => array_any($o->lines, fn (Line $l) => array_any($l->marks, fn (int $m) => $m > 4)),
    'any nested two' => fn (Order $o) => array_any($o->lines, fn (Line $l) => array_any($l->marks, fn (int $m) => $m > 4 && $m < 8)),
    'any nested outer' => fn (Order $o) => array_any($o->lines, fn (Line $l) => array_all($l->marks, fn (int $m) => $m < $l->qty && $m !== $o->total)),
    'any values' => fn (Order $o) => array_any($o->tags, fn (string $t) => str_starts_with($t, 'p')),
    'any values or' => fn (Order $o) => array_any($o->tags, fn (string $t) => $t === 'go' || $t === 'sql'),
    'count list' => fn (Order $o) => count($o->lines) > 2,
    'count zero' => fn (Order $o) => count($o->tags) === 0,
    'two fields' => fn (Order $o) => $o->total > $o->discount && $o->discount !== null,
    'two nullable fields' => fn (Order $o) => $o->note === $o->address->zip,
    'computed' => fn (Order $o) => $o->total * 2 - 1 > 10,
    'computed coalesce' => fn (Order $o) => $o->total - ($o->discount ?? 0) > 4,
    'modulo negative' => fn (Order $o) => $o->total % 3 === -1,
    'division' => fn (Order $o) => $o->total / 2 === 3.5,
    'ternary' => fn (Order $o) => ($o->paid ? $o->total : 0) > 5,
    'lower ascii' => fn (Order $o) => strtolower($o->note ?? '') === 'ada',
    'lower accents' => fn (Order $o) => mb_strtolower($o->note ?? '') === 'été',
    'length' => fn (Order $o) => mb_strlen($o->note ?? '') === 3,
    'bytes' => fn (Order $o) => strlen($o->note ?? '') === 5,
    'trim' => fn (Order $o) => trim($o->note ?? '', 'a') === 'd',
    'month' => fn (Order $o) => $o->at->format('Y-m') === '2026-01',
    'date equality' => fn (Order $o) => $o->at === $o->at,
];
$bad = 0;
foreach ($tests as $name => $closure) {
    try {
        set_error_handler(fn () => true); $php = array_values(array_map(fn ($o) => $o->id, array_filter($orders, $closure))); restore_error_handler();
        $q = where($closure, $expr);
        $db = array_column(aggregate('orders', [['$match' => $q], ['$project' => ['_id' => 1]], ['$sort' => ['_id' => 1]]]), '_id');
        $ok = $php === $db;
        $bad += $ok ? 0 : 1;
        printf("%s %-22s %3d %s %s\n", $ok ? 'ok ' : 'BAD', $name, count($php), $expr ? '$expr' : 'query', $ok ? '' : 'mongo '.count($db).' '.json_encode($q));
    } catch (Throwable $e) { ++$bad; printf("ERR %-22s %s\n", $name, substr($e->getMessage(), 0, 260)); }
}
echo count($tests), " predicates, $bad wrong\n";
