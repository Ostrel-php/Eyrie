<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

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
 *
 * @internal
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

    /** PHP functions on a collection relation: `array_any($u->orders, fn(Order $o) => ...)`. */
    private const array COLLECTION_FUNCTIONS = ['array_any' => 'any', 'array_all' => 'all', 'count' => 'count'];

    /** Query operator => lambda purpose, to tell apart several lambdas on the same line. */
    private const array OPERATORS = ['where' => 'where', 'orderBy' => 'order', 'orderByDescending' => 'order', 'select' => 'select', 'include' => 'include', 'link' => 'include', 'unlink' => 'include', 'update' => 'update',
        'any' => 'where', 'sum' => 'select', 'min' => 'select', 'max' => 'select', 'average' => 'select'];

    private Parser $parser;
    private Standard $printer;
    private NodeFinder $finder;
    /** @var array<string, array<Node>> */
    private array $files = [];

    // state of the lambda being parsed
    /** @var list<string> parameters of the query closure and of the closures nested in it, outermost first */
    private array $params = [];
    /** @var array{key: string, rows: string}|null the parameters of a groupBy() result closure */
    private ?array $group = null;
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

    /** @param 'where'|'order'|'select'|'include'|'update'|'group' $purpose */
    public function parse(LambdaSource $source, string $purpose): ParsedLambda
    {
        $lambda = $this->locate($source, $purpose);
        $body = $this->body($lambda);

        if ('group' === $purpose) {
            // the entity only appears in the closures given to array_map(): it becomes scope 0 there
            $this->params = [];
            $this->group = ['key' => self::name($lambda->params[0]), 'rows' => self::name($lambda->params[1])];
        } else {
            $this->params = [self::name($lambda->params[0])];
            $this->group = null;
        }
        $this->slots = [];
        $this->needsBind = false;

        $node = match ($purpose) {
            'select', 'update', 'group' => $this->projection($body),
            'include' => $this->navigation($body),
            default => $this->convert($body),
        };

        return new ParsedLambda($node, $this->slots, $this->needsBind);
    }

    /** Finds the closure node in its source file from reflection. */
    private function locate(LambdaSource $source, string $purpose): Expr\ArrowFunction|Expr\Closure
    {
        $file = $this->file = $source->file;
        if ($source->partial) {
            throw new UntranslatableExpression("A partial function application (PHP 8.6) is not a translatable lambda ($file:{$source->startLine})");
        }
        if (!is_file($file)) {
            throw new UntranslatableExpression("Source not found for the closure ($file:{$source->startLine}): closures created by eval() are not supported");
        }

        $expected = 'group' === $purpose ? 2 : 1;
        if ($expected !== \count($source->params)) {
            throw new UntranslatableExpression(\sprintf('The lambda must have exactly %d parameter%s (%s:%d)', $expected, 1 === $expected ? '' : 's', $file, $source->startLine));
        }
        $used = $source->used;

        $candidates = $this->finder->find($this->ast($file), static fn (Node $n) => ($n instanceof Expr\ArrowFunction || $n instanceof Expr\Closure)
            && $n->getStartLine() === $source->startLine
            && $n->getEndLine() === $source->endLine
            && array_map(self::name(...), $n->params) === $source->params);
        /** @var list<Expr\ArrowFunction|Expr\Closure> $candidates as filtered above */

        // Several lambdas on the same lines: tell them apart by the calling operator, then by the captured variables.
        if (\count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn ($n) => \in_array($this->operator($n), [null, $purpose], true)
                && $this->usedVariables($n) === $used));
        }
        $bodies = array_unique(array_map(fn ($n) => $this->printer->prettyPrintExpr($n), $candidates));
        if (1 !== \count($bodies)) {
            throw new UntranslatableExpression(\sprintf('%s lambdas have the same signature on lines %d-%d of %s: put them on separate lines', \count($bodies) ?: 'No', $source->startLine, $source->endLine, $file));
        }

        return $candidates[0];
    }

    /** Purpose deduced from `->where(fn...)` / `->select(fn...)`, null when the lambda is not passed directly to an operator. */
    private function operator(Node $lambda): ?string
    {
        $arg = $lambda->getAttribute('parent');
        $call = $arg instanceof Node ? $arg->getAttribute('parent') : null;

        return $arg instanceof Node\Arg && $call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
            ? self::OPERATORS[$call->name->toString()] ?? null
            : null;
    }

    /**
     * The variables a closure captures: its `use` list, or the free variables of an arrow function.
     *
     * @return list<string>
     */
    public function usedVariables(Expr\ArrowFunction|Expr\Closure $n): array
    {
        if ($n instanceof Expr\Closure) {
            $names = array_map(self::name(...), $n->uses);
        } else {
            $names = [];
            $params = array_map(self::name(...), $this->finder->findInstanceOf($n, Node\Param::class));
            foreach ($this->finder->findInstanceOf($n->expr, Expr\Variable::class) as $variable) {
                if (\is_string($variable->name) && !\in_array($variable->name, $params, true) && 'this' !== $variable->name) {
                    $names[$variable->name] = $variable->name;
                }
            }
            $names = array_values($names);
        }
        sort($names);

        return $names;
    }

    /** @return array<Node> */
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
        if (1 === \count($lambda->stmts) && $lambda->stmts[0] instanceof Node\Stmt\Return_ && null !== $lambda->stmts[0]->expr) {
            return $lambda->stmts[0]->expr;
        }
        throw $this->untranslatable('The closure body must be a single `return <expression>;`', $lambda);
    }

    private function projection(Expr $e): Expression\Node
    {
        if ($e instanceof Expr\New_ && $e->class instanceof Node\Name) {
            $class = $e->class->toString();
            if (!class_exists($class)) {
                throw $this->untranslatable('Unknown class in a projection', $e);
            }

            return new Expression\NewObject($class, $this->arguments($e));
        }
        if ($e instanceof Expr\Array_) {
            $items = [];
            foreach ($e->items as $i => $item) {
                if ($item->unpack || $item->byRef) {
                    throw $this->untranslatable('Spread and references are not supported in a projection', $e);
                }
                $key = match (true) {
                    null === $item->key => $i,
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

        if ($e instanceof Expr\Variable && null !== $this->group && \in_array($e->name, $this->group, true)) {
            return $e->name === $this->group['key']
                ? new Expression\GroupKey()
                : throw $this->untranslatable('The rows of a group can only be aggregated: count(), array_sum(), min() or max()', $e);
        }

        return match (true) {
            $e instanceof Expr\PropertyFetch, $e instanceof Expr\NullsafePropertyFetch => $this->member($e),
            $e instanceof BinaryOp\Pipe => $this->convert($this->desugarPipe($e)),
            $e instanceof BinaryOp && isset(self::BINARY[$e::class]) => new Expression\Binary(self::BINARY[$e::class], $this->convert($e->left), $this->convert($e->right)),
            $e instanceof Expr\BooleanNot => new Expression\Not($this->convert($e->expr)),
            $e instanceof Expr\Ternary && null !== $e->if => new Expression\Conditional($this->convert($e->cond), $this->convert($e->if), $this->convert($e->else)),
            $e instanceof Expr\FuncCall => $this->call($e),
            default => throw $this->untranslatable('Expression cannot be translated to SQL', $e),
        };
    }

    /** `$x |> f(...)`, `$x |> f(?, 'a')` (PHP 8.6) and `$x |> fn($v) => ...` become an expression without pipe. */
    private function desugarPipe(BinaryOp\Pipe $e): Expr
    {
        $rhs = $e->right;
        if ($rhs instanceof Expr\FuncCall && $rhs->isPartialFunctionApplication()) {
            $holes = array_filter($rhs->getRawArgs(), static fn ($a) => !$a instanceof Node\Arg);
            if (1 === \count($holes)) {
                $args = array_map(static fn ($a) => $a instanceof Node\Arg ? $a : new Node\Arg($e->left, name: $a instanceof Node\ArgPlaceholder ? $a->name : null), $rhs->getRawArgs());

                return new Expr\FuncCall($rhs->name, $args, $rhs->getAttributes());
            }
        }
        if ($rhs instanceof Expr\ArrowFunction && 1 === \count($rhs->params)) {
            $substitute = new class(self::name($rhs->params[0]), $e->left) extends NodeVisitorAbstract {
                public function __construct(private string $name, private Expr $value)
                {
                }

                public function leaveNode(Node $node): ?Node
                {
                    return $node instanceof Expr\Variable && $node->name === $this->name ? $this->value : null;
                }
            };

            return self::expression(new NodeTraverser(new CloningVisitor(), $substitute)->traverse([$rhs->expr])[0]);
        }
        throw $this->untranslatable('Only `|> f(...)`, `|> f(?, ...)` and `|> (fn($x) => ...)` can be translated', $e);
    }

    /** `$o->user->country->code`, with `->` or `?->`: a path of properties from a lambda parameter. */
    private function member(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e): Expression\Member
    {
        $path = [];
        $node = $e;
        while ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) {
            if (!$node->name instanceof Node\Identifier) {
                throw $this->untranslatable('Dynamic property names are not supported', $e);
            }
            array_unshift($path, $node->name->toString());
            $node = $node->var;
        }
        // the innermost parameter wins when a nested closure reuses a name
        $scope = $node instanceof Expr\Variable ? array_search($node->name, array_reverse($this->params, true), true) : false;
        if (false === $scope) {
            throw $this->untranslatable('Only properties of the lambda parameters can be read', $e);
        }

        return new Expression\Member($scope, $path);
    }

    /** The body of an include() closure: a path of relations (`$o->user->country`), or an array of paths. */
    private function navigation(Expr $e): Expression\ArrayLiteral
    {
        $paths = [];
        foreach ($e instanceof Expr\Array_ ? array_column($e->items, 'value') : [$e] as $item) {
            $member = $item instanceof Expr\PropertyFetch || $item instanceof Expr\NullsafePropertyFetch ? $this->member($item) : null;
            $paths[] = null !== $member && 0 === $member->scope ? $member : throw $this->untranslatable('include() expects a path of relations, such as fn(Order $o) => $o->user, or an array of paths', $e);
        }

        return new Expression\ArrayLiteral($paths);
    }

    /** A closure passed to array_any() or array_all(): its parameter is a new scope. */
    private function lambda(Expr $e): Expression\Lambda
    {
        if (!$e instanceof Expr\ArrowFunction && !$e instanceof Expr\Closure || 1 !== \count($e->params)) {
            throw $this->untranslatable('Expected a closure with one parameter', $e);
        }
        $this->params[] = self::name($e->params[0]);
        try {
            return new Expression\Lambda($this->convert($this->body($e)));
        } finally {
            array_pop($this->params);
        }
    }

    private function call(Expr\FuncCall $e): Expression\Node
    {
        $name = $e->name instanceof Node\Name ? ltrim($e->name->toLowerString(), '\\') : '';
        if (null !== $this->group && \in_array($name, ['count', 'array_sum', 'min', 'max'], true)) {
            return $this->aggregate($name, $e);
        }
        if (isset(self::COLLECTION_FUNCTIONS[$name])) {
            $function = self::COLLECTION_FUNCTIONS[$name];
            $args = $e->getRawArgs();
            if (!($args[0] ?? null) instanceof Node\Arg || ('count' === $function) !== (1 === \count($args)) || 2 < \count($args)) {
                throw $this->untranslatable("Expected $name(\$entity->collection".('count' === $function ? ')' : ', fn(...) => ...)'), $e);
            }
            $collection = $args[0]->value;
            if (!$collection instanceof Expr\PropertyFetch && !$collection instanceof Expr\NullsafePropertyFetch) {
                throw $this->untranslatable("The first argument of $name() must be a collection relation", $e);
            }
            $callback = $args[1] ?? null;

            return new Expression\Call($function, null === $callback ? [$this->member($collection)] : [
                $this->member($collection),
                $this->lambda($callback instanceof Node\Arg ? $callback->value : throw $this->untranslatable('Expected a closure', $e)),
            ]);
        }
        $function = self::FUNCTIONS[$name] ?? throw $this->untranslatable('Function cannot be translated to SQL', $e);
        $args = array_values($this->arguments($e));
        if ('in' === $function) {
            $args = \array_slice($args, 0, 2); // the third argument ($strict) has no SQL equivalent
        }

        return new Expression\Call($function, $args);
    }

    /**
     * An aggregate over the rows of a group: `count($rows)`, `array_sum(array_column($rows, 'amount'))`,
     * `max(array_map(fn(Order $o) => $o->amount, $rows))`.
     */
    private function aggregate(string $name, Expr\FuncCall $e): Expression\Aggregate
    {
        $args = $e->getRawArgs();
        $arg = 1 === \count($args) && $args[0] instanceof Node\Arg ? $args[0]->value : throw $this->untranslatable("Expected $name() with a single argument", $e);
        $rows = static fn (Expr $value, string $rows): bool => $value instanceof Expr\Variable && $value->name === $rows;
        $group = $this->group ?? throw new \LogicException('Aggregates are parsed in a group');
        if ('count' === $name) {
            return $rows($arg, $group['rows']) ? new Expression\Aggregate('count') : throw $this->untranslatable('Expected count($rows) on the rows of the group', $e);
        }

        $function = match ($name) {
            'array_sum' => 'sum',
            'min' => 'min',
            default => 'max',
        };
        $inner = $arg instanceof Expr\FuncCall && $arg->name instanceof Node\Name ? $arg->name->toLowerString() : '';
        $innerArgs = $arg instanceof Expr\FuncCall ? $arg->getRawArgs() : [];
        if ('array_column' === $inner && 2 === \count($innerArgs) && $innerArgs[0] instanceof Node\Arg && $rows($innerArgs[0]->value, $group['rows'])
            && $innerArgs[1] instanceof Node\Arg && $innerArgs[1]->value instanceof Node\Scalar\String_) {
            return new Expression\Aggregate($function, new Expression\Member(0, [$innerArgs[1]->value->value]));
        }
        if ('array_map' === $inner && 2 === \count($innerArgs) && $innerArgs[0] instanceof Node\Arg && $innerArgs[1] instanceof Node\Arg && $rows($innerArgs[1]->value, $group['rows'])) {
            return new Expression\Aggregate($function, $this->lambda($innerArgs[0]->value)->body);
        }

        throw $this->untranslatable("Expected $name(array_column(\$rows, 'property')) or $name(array_map(fn(...) => ..., \$rows))", $e);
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

        $this->needsBind = $this->needsBind || null !== $this->finder->findFirst($e, static fn (Node $n) => ($n instanceof Expr\Variable && 'this' === $n->name)
            || ($n instanceof Node\Name && $n->isSpecialClassName()));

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
                if ($node instanceof Expr\Variable && \is_string($node->name) && 'this' !== $node->name) {
                    return new Expr\ArrayDimFetch(new Expr\Variable('__v'), new Node\Scalar\String_($node->name));
                }

                return null;
            }
        };

        return self::expression(new NodeTraverser(new CloningVisitor(), $rewriter)->traverse([$e])[0]);
    }

    private function dependsOnParam(Expr $e): bool
    {
        $names = null === $this->group ? $this->params : [...$this->params, ...array_values($this->group)];

        return null !== $this->finder->findFirst($e, static fn (Node $n) => $n instanceof Expr\Variable && \in_array($n->name, $names, true));
    }

    /** The name of a lambda parameter or of a variable captured with `use`. */
    private static function name(Node\Param|Node\ClosureUse $node): string
    {
        return $node->var instanceof Expr\Variable && \is_string($node->var->name)
            ? $node->var->name
            : throw new UntranslatableExpression('Variable variables are not supported in a lambda');
    }

    private static function expression(Node $node): Expr
    {
        return $node instanceof Expr ? $node : throw new \LogicException('A rewritten expression is no longer an expression');
    }

    private function untranslatable(string $reason, Node $node): UntranslatableExpression
    {
        $code = $node instanceof Expr ? $this->printer->prettyPrintExpr($node) : $this->printer->prettyPrint([$node]);

        return UntranslatableExpression::at($reason, $code, $this->file, $node->getStartLine());
    }
}
