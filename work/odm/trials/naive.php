<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
use MongoDB\BSON\{Regex, UTCDateTime, ObjectId};
drop('n');
insertAll('n', [
 ['_id' => 1, 'name' => 'ada', 'password' => 'secret', 'age' => 30, 'score' => 5, 'lines' => [['sku' => 'A', 'qty' => 1], ['sku' => 'B', 'qty' => 9]], 'tags' => ['a']],
 ['_id' => 2, 'name' => 'Élodie', 'password' => 'x', 'age' => null, 'lines' => [['sku' => 'A', 'qty' => 9]], 'tags' => []],
 ['_id' => 3, 'name' => 'ÉLODIE', 'password' => '$name', 'lines' => [], 'a' => 1, 'b' => 2],
 ['_id' => 4, 'name' => 'secret', 'password' => 'secret', 'age' => '30'],
]);
$ids = fn (array $m, array $o = []) => json_encode(array_column(aggregate('n', [['$match' => $m], ['$sort' => ['_id' => 1]]], $o), '_id'));
$show = function (string $l, callable $f) { try { echo str_pad($l, 62), $f(), "\n"; } catch (Throwable $e) { echo str_pad($l, 62), 'ERROR ', $e->getCode(), ' ', substr($e->getMessage(), 0, 150), "\n"; } };
echo "-- injection\n";
$show("name: value ['\$ne' => ''] sent as is", fn () => $ids(['name' => ['$ne' => '']]));
$show("name: {\$eq: ['\$ne' => '']}", fn () => $ids(['name' => ['$eq' => ['$ne' => '']]]));
$show("\$in: [['\$ne' => '']]", fn () => $ids(['name' => ['$in' => [['$ne' => '']]]]));
$show("\$expr name = '\$password' as is", fn () => $ids(['$expr' => ['$eq' => ['$name', '$password']]]));
$show("\$expr name = {\$literal: '\$password'}", fn () => $ids(['$expr' => ['$eq' => ['$name', ['$literal' => '$password']]]]));
echo "-- null, missing, types\n";
$show('age < 40 (query)', fn () => $ids(['age' => ['$lt' => 40]]));
$show('age < 40 ($expr)', fn () => $ids(['$expr' => ['$lt' => ['$age', 40]]]));
$show('age = null (query)', fn () => $ids(['age' => null]));
$show('age = null ($expr)', fn () => $ids(['$expr' => ['$eq' => ['$age', null]]]));
$show('age > 5 ($expr): a text is greater than any number', fn () => $ids(['$expr' => ['$gt' => ['$age', 5]]]));
$show("age = '30'", fn () => $ids(['age' => '30']));
$show('lines.sku = A and lines.qty > 5, without $elemMatch', fn () => $ids(['lines.sku' => 'A', 'lines.qty' => ['$gt' => 5]]));
$show('lines $elemMatch sku = A, qty > 5', fn () => $ids(['lines' => ['$elemMatch' => ['sku' => 'A', 'qty' => ['$gt' => 5]]]]));
echo "-- case\n";
$show('$toLower(Élodie)', fn () => json_encode(aggregate('n', [['$match' => ['_id' => ['$in' => [2, 3]]]], ['$project' => ['l' => ['$toLower' => '$name']]]]), JSON_UNESCAPED_UNICODE));
$show('regex /^élodie$/i', fn () => $ids(['name' => new Regex('^élodie$', 'i')]));
$show('regex /^élodie$/iu', fn () => $ids(['name' => new Regex('^élodie$', 'iu')]));
$show('collation fr strength 2 = élodie', fn () => $ids(['name' => 'élodie'], ['collation' => ['locale' => 'fr', 'strength' => 2]]));
$show('collation fr strength 2 = elodie', fn () => $ids(['name' => 'elodie'], ['collation' => ['locale' => 'fr', 'strength' => 2]]));
echo "-- errors\n";
$show('5 / 0', fn () => $ids(['$expr' => ['$eq' => [['$divide' => ['$_id', 0]], 1]]]));
$show('$strLenCP(null)', fn () => $ids(['$expr' => ['$eq' => [['$strLenCP' => '$age'], 1]]]));
$show('$concat with a number', fn () => $ids(['$expr' => ['$eq' => [['$concat' => ['$name', 1]], 'a']]]));
echo "-- update\n";
$up = function (array $u) { run(['update' => 'n', 'updates' => [['q' => ['_id' => 3], 'u' => $u]]]); return json_encode(aggregate('n', [['$match' => ['_id' => 3]], ['$project' => ['a' => 1, 'b' => 1, 'lines' => 1, 'password' => 1]]])[0], JSON_UNESCAPED_UNICODE); };
$show('swap a and b in one $set of a pipeline', fn () => $up([['$set' => ['a' => '$b', 'b' => '$a']]]));
$show('pipeline $set with a text of the user, $name', fn () => $up([['$set' => ['password' => '$name']]]));
$show('pipeline $set with $literal', fn () => $up([['$set' => ['password' => ['$literal' => '$name']]]]));
echo "-- dates\n";
$d = new DateTimeImmutable('2026-03-01 12:00:00.123456'); $b = new UTCDateTime($d);
echo '   ', $d->format('H:i:s.u'), ' -> ', $b->toDateTimeImmutable()->format('H:i:s.u e'), "\n";
$show('Y-m in Europe/Paris', fn () => json_encode(aggregate('n', [['$limit' => 1], ['$project' => ['_id' => 0, 'm' => ['$dateToString' => ['date' => ['$literal' => new UTCDateTime(new DateTimeImmutable('2026-03-31 23:30 UTC'))], 'format' => '%Y-%m', 'timezone' => 'Europe/Paris']]]]])));
$show('order asc of age', fn () => json_encode(array_column(aggregate('n', [['$sort' => ['age' => 1, '_id' => 1]]]), '_id')));
