<?php

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression;
use Eyrie\Expression\Op;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * PHP closure -> expression tree. Cold path only: the result is cached by LambdaCompiler.
 */
final class LambdaParser
{
    private const array BINARY = [
        BinaryOp\Equal::class => Op::Eq,
        BinaryOp\Identical::class => Op::Eq,
        BinaryOp\NotEqual::class => Op::Neq,
        BinaryOp\NotIdentical::class => Op::Neq,
        BinaryOp\Smaller::class => Op::Lt,
        BinaryOp\SmallerOrEqual::class => Op::Lte,
        BinaryOp\Greater::class => Op::Gt,
        BinaryOp\GreaterOrEqual::class => Op::Gte,
        BinaryOp\BooleanAnd::class => Op::And,
        BinaryOp\LogicalAnd::class => Op::And,
        BinaryOp\BooleanOr::class => Op::Or,
        BinaryOp\LogicalOr::class => Op::Or,
        BinaryOp\Plus::class => Op::Add,
        BinaryOp\Minus::class => Op::Sub,
        BinaryOp\Mul::class => Op::Mul,
        BinaryOp\Div::class => Op::Div,
        BinaryOp\Mod::class => Op::Mod,
        BinaryOp\Concat::class => Op::Concat,
        BinaryOp\Coalesce::class => Op::Coalesce,
    ];

    /** PHP functions that can be translated when applied to the entity. */
    private const array FUNCTIONS = [
        'str_starts_with' => 'startsWith',
        'str_ends_with' => 'endsWith',
        'str_contains' => 'contains',
        'in_array' => 'in',
        'strtolower' => 'lower',
        'mb_strtolower' => 'lower',
        'strtoupper' => 'upper',
        'mb_strtoupper' => 'upper',
        'strlen' => 'byteLength',
        'mb_strlen' => 'length',
        'trim' => 'trim',
        'abs' => 'abs',
    ];

    /** Query operator => lambda purpose, to tell apart several lambdas on the same line. */
    private const array OPERATORS = ['where' => 'where', 'orderBy' => 'order', 'orderByDescending' => 'order', 'select' => 'select'];

    private Parser $parser;
    private Standard $printer;
    private NodeFinder $finder;
    /** @var array<string, list<Node\Stmt>> */
    private array $files = [];

    // state of the lambda being parsed
    private string $param = '';
    private string $file = '';
    /** @var list<string> */
    private array $slots = [];
    private bool $needsBind = false;

    public function __construct()
    {
        $this->parser = new ParserFactory()->createForHostVersion();
        $this->printer = new Standard();
        $this->finder = new NodeFinder();
    }

    /** @param 'where'|'order'|'select' $purpose */
    public function parse(\ReflectionFunction $r, string $purpose): ParsedLambda
    {
        $lambda = $this->locate($r, $purpose);
        $body = $this->body($lambda);

        $this->param = $lambda->params[0]->var->name;
        $this->slots = [];
        $this->needsBind = false;

        $node = $purpose === 'select' ? $this->projection($body) : $this->convert($body);

        return new ParsedLambda($node, $this->slots, $this->needsBind);
    }

    /** Finds the closure node in its source file from reflection. */
    private function locate(\ReflectionFunction $r, string $purpose): Expr\ArrowFunction|Expr\Closure
    {
        $file = $this->file = (string) $r->getFileName();
        if (str_starts_with($r->getName(), '{closure:pfa:')) {
            throw new UntranslatableExpression("A partial function application (PHP 8.6) is not a translatable lambda ($file:{$r->getStartLine()})");
        }
        if (!is_file($file)) {
            throw new UntranslatableExpression("Source not found for the closure ($file:{$r->getStartLine()}): closures created by eval() are not supported");
        }

        $params = array_map(static fn(\ReflectionParameter $p) => $p->name, $r->getParameters());
        if (\count($params) !== 1) {
            throw new UntranslatableExpression(sprintf('The lambda must have exactly one parameter (%s:%d)', $file, $r->getStartLine()));
        }
        $used = array_keys($r->getClosureUsedVariables());
        sort($used);

        $candidates = $this->finder->find($this->ast($file), static fn(Node $n) => ($n instanceof Expr\ArrowFunction || $n instanceof Expr\Closure)
            && $n->getStartLine() === $r->getStartLine()
            && $n->getEndLine() === $r->getEndLine()
            && array_map(static fn(Node\Param $p) => $p->var->name, $n->params) === $params);

        // Several lambdas on the same lines: tell them apart by the calling operator, then by the captured variables.
        if (\count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn($n) => \in_array($this->operator($n), [null, $purpose], true)
                && $this->usedVariables($n) == $used));
        }
        $bodies = array_unique(array_map(fn($n) => $this->printer->prettyPrintExpr($n), $candidates));
        if (\count($bodies) !== 1) {
            throw new UntranslatableExpression(sprintf(
                '%s lambdas have the same signature on lines %d-%d of %s: put them on separate lines',
                \count($bodies) ?: 'No', $r->getStartLine(), $r->getEndLine(), $file,
            ));
        }

        return $candidates[0];
    }

    /** Purpose deduced from `->where(fn...)` / `->select(fn...)`, null when the lambda is not passed directly to an operator. */
    private function operator(Node $lambda): ?string
    {
        $arg = $lambda->getAttribute('parent');
        $call = $arg?->getAttribute('parent');
        return $arg instanceof Node\Arg && $call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
            ? self::OPERATORS[$call->name->toString()] ?? null
            : null;
    }

    /** @return list<string> */
    private function usedVariables(Expr\ArrowFunction|Expr\Closure $n): array
    {
        if ($n instanceof Expr\Closure) {
            $names = array_map(static fn(Node\ClosureUse $u) => $u->var->name, $n->uses);
        } else {
            $param = $n->params[0]->var->name;
            $vars = $this->finder->findInstanceOf($n->expr, Expr\Variable::class);
            $names = array_unique(array_filter(array_map(static fn(Expr\Variable $v) => $v->name, $vars), static fn($v) => \is_string($v) && $v !== $param && $v !== 'this'));
        }
        sort($names);
        return array_values($names);
    }

    /** @return list<Node\Stmt> */
    private function ast(string $file): array
    {
        if (!isset($this->files[$file])) {
            $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor());
            $this->files[$file] = $traverser->traverse($this->parser->parse((string) file_get_contents($file)) ?? []);
        }
        return $this->files[$file];
    }

    private function body(Expr\ArrowFunction|Expr\Closure $lambda): Expr
    {
        if ($lambda instanceof Expr\ArrowFunction) {
            return $lambda->expr;
        }
        if (\count($lambda->stmts) === 1 && $lambda->stmts[0] instanceof Node\Stmt\Return_ && $lambda->stmts[0]->expr !== null) {
            return $lambda->stmts[0]->expr;
        }
        throw $this->untranslatable('The closure body must be a single `return <expression>;`', $lambda);
    }

    private function projection(Expr $e): Expression\Node
    {
        if ($e instanceof Expr\New_ && $e->class instanceof Node\Name) {
            return new Expression\NewObject($e->class->toString(), $this->arguments($e));
        }
        if ($e instanceof Expr\Array_) {
            $items = [];
            foreach ($e->items as $i => $item) {
                if ($item->unpack || $item->byRef) {
                    throw $this->untranslatable('Spread and references are not supported in a projection', $e);
                }
                $key = match (true) {
                    $item->key === null => $i,
                    $item->key instanceof Node\Scalar\String_, $item->key instanceof Node\Scalar\Int_ => $item->key->value,
                    default => throw $this->untranslatable('Projection keys must be literals', $e),
                };
                $items[$key] = $this->convert($item->value);
            }
            return new Expression\ArrayLiteral($items);
        }
        return $this->convert($e);
    }

    /** @return array<int|string, Expression\Node> */
    private function arguments(Expr\New_|Expr\FuncCall $call): array
    {
        $args = [];
        foreach ($call->args as $i => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef) {
                throw $this->untranslatable('Spread, by-reference and placeholder arguments are not supported', $call);
            }
            $args[$arg->name?->toString() ?? $i] = $this->convert($arg->value);
        }
        return $args;
    }

    private function convert(Expr $e): Expression\Node
    {
        if (!$this->dependsOnParam($e)) {
            return $this->local($e);
        }

        return match (true) {
            $e instanceof Expr\PropertyFetch, $e instanceof Expr\NullsafePropertyFetch => $this->member($e),
            $e instanceof BinaryOp\Pipe => $this->convert($this->desugarPipe($e)),
            $e instanceof BinaryOp && isset(self::BINARY[$e::class]) => new Expression\Binary(self::BINARY[$e::class], $this->convert($e->left), $this->convert($e->right)),
            $e instanceof Expr\BooleanNot => new Expression\Not($this->convert($e->expr)),
            $e instanceof Expr\Ternary && $e->if !== null => new Expression\Conditional($this->convert($e->cond), $this->convert($e->if), $this->convert($e->else)),
            $e instanceof Expr\FuncCall => $this->call($e),
            default => throw $this->untranslatable('Expression cannot be translated to SQL', $e),
        };
    }

    /** `$x |> f(...)`, `$x |> f(?, 'a')` (PHP 8.6) and `$x |> fn($v) => ...` become an expression without pipe. */
    private function desugarPipe(BinaryOp\Pipe $e): Expr
    {
        $rhs = $e->right;
        if ($rhs instanceof Expr\FuncCall && $rhs->isPartialFunctionApplication()) {
            $holes = array_filter($rhs->getRawArgs(), static fn($a) => !$a instanceof Node\Arg);
            if (\count($holes) === 1) {
                $args = array_map(static fn($a) => $a instanceof Node\Arg ? $a : new Node\Arg($e->left, name: $a->name ?? null), $rhs->getRawArgs());
                return new Expr\FuncCall($rhs->name, $args, $rhs->getAttributes());
            }
        }
        if ($rhs instanceof Expr\ArrowFunction && \count($rhs->params) === 1) {
            $substitute = new class($rhs->params[0]->var->name, $e->left) extends NodeVisitorAbstract {
                public function __construct(private string $name, private Expr $value) {}

                public function leaveNode(Node $node): ?Node
                {
                    return $node instanceof Expr\Variable && $node->name === $this->name ? $this->value : null;
                }
            };
            return new NodeTraverser(new CloningVisitor(), $substitute)->traverse([$rhs->expr])[0];
        }
        throw $this->untranslatable('Only `|> f(...)`, `|> f(?, ...)` and `|> (fn($x) => ...)` can be translated', $e);
    }

    private function member(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e): Expression\Member
    {
        // shortcut: no navigation yet ($u->address->city, $u->orders), add it with relations.
        if (!$e->var instanceof Expr\Variable || $e->var->name !== $this->param || !$e->name instanceof Node\Identifier) {
            throw $this->untranslatable('Only a direct access to a property of the parameter is supported', $e);
        }
        return new Expression\Member($e->name->toString());
    }

    private function call(Expr\FuncCall $e): Expression\Call
    {
        $name = $e->name instanceof Node\Name ? ltrim($e->name->toLowerString(), '\\') : '';
        $function = self::FUNCTIONS[$name] ?? throw $this->untranslatable('Function cannot be translated to SQL', $e);
        $args = array_values($this->arguments($e));
        if ($function === 'in') {
            $args = \array_slice($args, 0, 2); // the third argument ($strict) has no SQL equivalent
        }
        return new Expression\Call($function, $args);
    }

    /** Subtree independent of the entity: evaluated in PHP at run time (EF's "funcletization"). */
    private function local(Expr $e): Expression\Node
    {
        if ($e instanceof Node\Scalar\Int_ || $e instanceof Node\Scalar\Float_) {
            return new Expression\Literal($e->value);
        }
        if ($e instanceof Expr\ConstFetch && \in_array($e->name->toLowerString(), ['true', 'false', 'null'], true)) {
            return new Expression\Literal(\constant($e->name->toLowerString()));
        }

        $this->needsBind = $this->needsBind || $this->finder->findFirst($e, static fn(Node $n) => ($n instanceof Expr\Variable && $n->name === 'this')
            || ($n instanceof Node\Name && $n->isSpecialClassName())) !== null;

        $this->slots[] = $this->printer->prettyPrintExpr($this->rewriteVariables($e));
        return new Expression\Captured(\count($this->slots) - 1);
    }

    /** $x becomes $__v['x']: the values come from ReflectionFunction::getClosureUsedVariables(). */
    private function rewriteVariables(Expr $e): Expr
    {
        // shortcut: also renames the parameters of a closure nested in the local expression (array_map(fn($x) => ...)), rare in a predicate; track bound names when it matters.
        $rewriter = new class extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof Expr\Variable && \is_string($node->name) && $node->name !== 'this') {
                    return new Expr\ArrayDimFetch(new Expr\Variable('__v'), new Node\Scalar\String_($node->name));
                }
                return null;
            }
        };
        return new NodeTraverser(new CloningVisitor(), $rewriter)->traverse([$e])[0];
    }

    private function dependsOnParam(Expr $e): bool
    {
        return $this->finder->findFirst($e, fn(Node $n) => $n instanceof Expr\Variable && $n->name === $this->param) !== null;
    }

    private function untranslatable(string $reason, Node $node): UntranslatableExpression
    {
        $code = $node instanceof Expr ? $this->printer->prettyPrintExpr($node) : $this->printer->prettyPrint([$node]);
        return UntranslatableExpression::at($reason, $code, $this->file, $node->getStartLine());
    }
}
