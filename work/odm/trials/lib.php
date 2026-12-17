<?php
declare(strict_types=1);
require '/app/vendor/autoload.php';

use Eyrie\Closure\{LambdaParser, LambdaSource};
use Eyrie\Expression as X;
use Eyrie\Expression\Op;
use MongoDB\Driver\{Manager, BulkWrite, Command};

/** Marks what the query language cannot say: the caller uses $expr. */
final class NeedsExpr extends Exception {}

/** Prototype: the predicates of the expression tree, to the query language when it can, to $expr otherwise. */
final class Mql
{
    const NEVER = ['$nor' => [[]]];
    /** @var list<string> */ private array $vars = [];
    public bool $usedExpr = false;
    public function __construct(private array $v) {}

    public function match(X\Node $n): array
    {
        if ($n instanceof X\Binary && Op::And === $n->op) return ['$and' => [$this->match($n->left), $this->match($n->right)]];
        if ($n instanceof X\Binary && Op::Or === $n->op) return ['$or' => [$this->match($n->left), $this->match($n->right)]];
        if ($n instanceof X\Not) return ['$nor' => [$this->match($n->operand)]];
        try { return $this->q($n, 0); } catch (NeedsExpr) { $this->usedExpr = true; return ['$expr' => $this->e($n)]; }
    }

    private function isValue(X\Node $n): bool { return $n instanceof X\Literal || $n instanceof X\Captured; }
    private function value(X\Node $n): mixed
    {
        $v = $n instanceof X\Literal ? $n->value : $this->v[$n->slot];
        return self::bson($v);
    }
    public static function bson(mixed $v): mixed
    {
        return match (true) {
            $v instanceof DateTimeInterface => new MongoDB\BSON\UTCDateTime($v),
            $v instanceof BackedEnum => $v->value,
            is_array($v) => array_map(self::bson(...), $v),
            default => $v,
        };
    }

    /** Query language, for conditions on the parameter $scope only. Path '' = the element itself ($elemMatch on values). */
    private function q(X\Node $n, int $scope): array
    {
        if ($n instanceof X\Member) return $this->field($n, $scope, ['$eq' => true]);
        if ($n instanceof X\Not) return ['$nor' => [$this->q($n->operand, $scope)]];
        if ($n instanceof X\Binary) {
            if (Op::And === $n->op) return ['$and' => [$this->q($n->left, $scope), $this->q($n->right, $scope)]];
            if (Op::Or === $n->op) return ['$or' => [$this->q($n->left, $scope), $this->q($n->right, $scope)]];
            $op = [Op::Eq->name => '$eq', 'Neq' => '$ne', 'Lt' => '$lt', 'Lte' => '$lte', 'Gt' => '$gt', 'Gte' => '$gte'][$n->op->name] ?? throw new NeedsExpr();
            [$l, $r] = [$n->left, $n->right];
            if ($this->isValue($l)) { [$l, $r] = [$r, $l]; $op = ['$lt' => '$gt', '$lte' => '$gte', '$gt' => '$lt', '$gte' => '$lte'][$op] ?? $op; }
            if (!$l instanceof X\Member || !$this->isValue($r)) throw new NeedsExpr();
            $v = $this->value($r);
            if (null === $v && !in_array($op, ['$eq', '$ne'], true)) return self::NEVER;
            return $this->field($l, $scope, [$op => $v]);
        }
        if ($n instanceof X\Call) {
            $a = $n->args;
            switch ($n->name ?? $n->function) {
                case 'startsWith': case 'endsWith': case 'contains':
                    if (!$a[0] instanceof X\Member || !$this->isValue($a[1])) throw new NeedsExpr();
                    $v = $this->value($a[1]);
                    if (null === $v) return self::NEVER;
                    $f = $n->name ?? $n->function;
                    $q = self::quote($v);
                    return $this->field($a[0], $scope, ['$regex' => new MongoDB\BSON\Regex(match ($f) { 'startsWith' => '^'.$q, 'endsWith' => $q.'\z', default => $q }, 's')]);
                case 'in':
                    if ($a[0] instanceof X\Member && $this->isValue($a[1])) return $this->field($a[0], $scope, ['$in' => array_values($this->value($a[1]))]);
                    if ($this->isValue($a[0]) && $a[1] instanceof X\Member) return $this->field($a[1], $scope, ['$elemMatch' => ['$eq' => $this->value($a[0])]]);
                    throw new NeedsExpr();
                case 'any': return $this->field($a[0], $scope, ['$elemMatch' => $this->element($a[1]->body, $scope + 1)]);
                case 'all': return ['$nor' => [$this->field($a[0], $scope, ['$elemMatch' => ['$nor' => [$this->q($a[1]->body, $scope + 1)]]])]];
            }
        }
        throw new NeedsExpr();
    }
    private function element(X\Node $n, int $scope): array
    {
        $q = $this->q($n, $scope);
        return array_key_exists('', $q) ? $q[''] : (self::hasEmpty($q) ? throw new NeedsExpr() : $q);
    }
    private static function hasEmpty(array $q): bool { foreach ($q as $k => $v) { if ('' === $k || is_array($v) && self::hasEmpty($v)) return true; } return false; }
    private function field(X\Member $m, int $scope, array $cond): array
    {
        if ($m->scope !== $scope) throw new NeedsExpr();
        return [self::path($m->path) => $cond];
    }
    public static function path(array $p): string { return implode('.', array_map(fn ($x) => 'id' === $x ? '_id' : $x, $p)); }
    public static function quote(string $s): string { return preg_replace('/[^\w\s\x80-\xff]/', '\\\\$0', $s); }

    /** Aggregation expression. A missing field is null. */
    public function e(X\Node $n): mixed
    {
        if ($this->isValue($n)) return ['$literal' => $this->value($n)];
        if ($n instanceof X\Member) {
            $p = self::path($n->path);
            return ['$ifNull' => [0 === $n->scope ? '$'.$p : '$$v'.$n->scope.('' === $p ? '' : '.'.$p), null]];
        }
        if ($n instanceof X\Not) return ['$not' => [$this->e($n->operand)]];
        if ($n instanceof X\Conditional) return ['$cond' => [$this->e($n->condition), $this->e($n->then), $this->e($n->else)]];
        if ($n instanceof X\Binary) {
            $l = $this->e($n->left); $r = $this->e($n->right);
            return match ($n->op) {
                Op::And => ['$and' => [$l, $r]], Op::Or => ['$or' => [$l, $r]],
                Op::Eq => ['$eq' => [$l, $r]], Op::Neq => ['$ne' => [$l, $r]],
                // null is smaller than everything: an order with null is false
                Op::Lt => ['$and' => [['$gt' => [$l, null]], ['$lt' => [$l, $r]]]],
                Op::Lte => ['$and' => [['$gt' => [$l, null]], ['$lte' => [$l, $r]]]],
                Op::Gt => ['$and' => [['$gt' => [$r, null]], ['$gt' => [$l, $r]]]],
                Op::Gte => ['$and' => [['$gt' => [$r, null]], ['$gte' => [$l, $r]]]],
                Op::Add => ['$add' => [$l, $r]], Op::Sub => ['$subtract' => [$l, $r]], Op::Mul => ['$multiply' => [$l, $r]],
                Op::Div => ['$divide' => [$l, $r]], Op::Mod => ['$mod' => [$l, $r]],
                Op::Concat => ['$concat' => [['$toString' => $l], ['$toString' => $r]]],
                Op::Coalesce => ['$ifNull' => [$l, $r]],
            };
        }
        if ($n instanceof X\Call) {
            $a = $n->args; $f = $n->name ?? $n->function;
            $x = fn (int $i) => $this->e($a[$i]);
            $text = fn (int $i) => $this->e($a[$i]);
            return match ($f) {
                'any' => ['$anyElementTrue' => [['$map' => ['input' => ['$ifNull' => [$x(0), []]], 'as' => 'v'.($a[0]->scope + 1), 'in' => $this->e($a[1]->body)]]]],
                'all' => ['$allElementsTrue' => [['$map' => ['input' => ['$ifNull' => [$x(0), []]], 'as' => 'v'.($a[0]->scope + 1), 'in' => $this->e($a[1]->body)]]]],
                'count' => ['$size' => ['$ifNull' => [$x(0), []]]],
                'in' => ['$in' => [$x(0), ['$ifNull' => [$x(1), []]]]],
                'lower' => ['$toLower' => $text(0)], 'upper' => ['$toUpper' => $text(0)],
                'length' => ['$strLenCP' => ['$ifNull' => [$x(0), '']]], 'byteLength' => ['$strLenBytes' => ['$ifNull' => [$x(0), '']]],
                'startsWith' => ['$eq' => [['$indexOfCP' => [$text(0), $text(1)]], 0]],
                'contains' => ['$gte' => [['$indexOfCP' => [$text(0), $text(1)]], 0]],
                'abs' => ['$abs' => $x(0)], 'sqrt' => ['$sqrt' => $x(0)],
                'substring' => ['$substrCP' => [$x(0), $x(1), isset($a[2]) ? $x(2) : ['$strLenCP' => $x(0)]]],
                'trim' => ['$trim' => ['input' => $text(0), 'chars' => isset($a[1]) ? $x(1) : ['$literal' => " \n\r\t\v\0"]]],
                'format' => ['$dateToString' => ['date' => $x(0), 'format' => '%Y-%m', 'timezone' => date_default_timezone_get()]],
                default => throw new Exception("not in the prototype: $f"),
            };
        }
        throw new Exception('not in the prototype: '.$n::class);
    }
}

/** @return array{X\Node, list<mixed>} */
function tree(Closure $c, string $purpose = 'where'): array
{
    $r = new ReflectionFunction($c);
    $p = (new LambdaParser())->parse(LambdaSource::of($r), $purpose);
    $extract = eval('return function (array $__v): array { return ['.implode(', ', $p->slots).']; };');
    return [$p->body, ($p->needsBind ? Closure::bind($extract, $r->getClosureThis(), $r->getClosureScopeClass()?->name) : $extract)($r->getClosureUsedVariables())];
}
function where(Closure $c, ?bool &$expr = null): array
{
    [$n, $v] = tree($c);
    $m = new Mql($v);
    $q = $m->match($n);
    $expr = $m->usedExpr;
    return $q;
}
function mongo(): Manager { static $m; return $m ??= new Manager('mongodb://'.(getenv('M') ?: 'odm-mongo-9').':27017/?replicaSet=rs0'); }
function run(array $command, string $db = 'spike'): array
{
    $c = mongo()->executeCommand($db, new Command($command));
    $c->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
    return $c->toArray();
}
function aggregate(string $coll, array $pipeline, array $o = []): array { return run(['aggregate' => $coll, 'pipeline' => $pipeline, 'cursor' => new stdClass] + $o); }
function insertAll(string $coll, iterable $docs): void
{
    $b = new BulkWrite(['ordered' => true]); $n = 0;
    foreach ($docs as $d) { $b->insert($d); if (0 === ++$n % 10000) { mongo()->executeBulkWrite("spike.$coll", $b); $b = new BulkWrite(); } }
    if (count($b)) mongo()->executeBulkWrite("spike.$coll", $b);
}
function drop(string $coll): void { try { run(['drop' => $coll]); } catch (Throwable) {} }
function plan(string $coll, array $match): string
{
    $x = run(['explain' => ['find' => $coll, 'filter' => $match], 'verbosity' => 'executionStats'])[0];
    $stages = []; $walk = function ($s) use (&$walk, &$stages) { if (isset($s['stage'])) $stages[] = $s['stage'].(isset($s['indexName']) ? "({$s['indexName']})" : ''); foreach (['inputStage', 'inputStages', 'queryPlan'] as $k) if (isset($s[$k])) foreach (isset($s[$k][0]) ? $s[$k] : [$s[$k]] as $i) $walk($i); };
    $walk($x['queryPlanner']['winningPlan']);
    $e = $x['executionStats'];
    return sprintf('%s: %d results, %d documents read, %d keys, %d ms', implode(' < ', $stages), $e['nReturned'], $e['totalDocsExamined'], $e['totalKeysExamined'], $e['executionTimeMillis']);
}
