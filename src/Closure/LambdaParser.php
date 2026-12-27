<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression;
use Eyrie\Expression\Op;
use Eyrie\Mapping\SqlFunction;
use Eyrie\Query;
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
        'strtolower' => 'asciiLower',
        'mb_strtolower' => 'lower',
        'strtoupper' => 'asciiUpper',
        'mb_strtoupper' => 'upper',
        'strlen' => 'byteLength',
        'mb_strlen' => 'length',
        'trim' => 'trim',
        'ltrim' => 'ltrim',
        'rtrim' => 'rtrim',
        'mb_substr' => 'substring',
        'mb_strpos' => 'position',
        'abs' => 'abs',
        'sqrt' => 'sqrt',
    ];

    /** PHP functions working on bytes, where the database works on characters: the one to use instead. */
    private const array BYTE_FUNCTIONS = ['substr' => 'mb_substr', 'strpos' => 'mb_strpos'];

    /** PHP functions on a collection relation: `array_any($u->orders, fn(Order $o) => ...)`. */
    private const array COLLECTION_FUNCTIONS = ['array_any' => 'any', 'array_all' => 'all', 'count' => 'count'];

    /** Query operator => lambda purpose, to tell apart several lambdas on the same line. */
    private const array OPERATORS = ['where' => 'where', 'orderBy' => 'order', 'orderByDescending' => 'order', 'select' => 'select', 'include' => 'include', 'link' => 'include', 'unlink' => 'include', 'upsert' => 'include', 'insertMissing' => 'include', 'update' => 'update',
        'elements' => 'select', 'any' => 'where', 'sum' => 'select', 'min' => 'select', 'max' => 'select', 'average' => 'select'];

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
    private bool $hasQueries = false;

    /** @param string $language what the messages say that a closure is translated to */
    public function __construct(private readonly string $language = 'SQL')
    {
        $this->parser = new ParserFactory()->createForHostVersion();
        $this->printer = new Standard();
        $this->finder = new NodeFinder();
    }

    /**
     * @param 'where'|'order'|'select'|'include'|'update'|'group' $purpose
     * @param bool                                                $hasDocument see Language::hasDocument()
     */
    public function parse(LambdaSource $source, string $purpose, bool $hasDocument = false): ParsedLambda
    {
        $lambda = $this->locate($source, $purpose, $hasDocument);
        $body = $this->body($lambda);

        if ('group' === $purpose) {
            // the entity only appears in the closures given to array_map(): it becomes scope 0 there
            $this->params = [];
            $this->group = ['key' => self::name($lambda->params[0]), 'rows' => self::name($lambda->params[1])];
        } else {
            // the scope of the document is kept when the closure does not take it
            $this->params = [self::name($lambda->params[0]), ...($hasDocument ? [isset($lambda->params[1]) ? self::name($lambda->params[1]) : ''] : [])];
            $this->group = null;
        }
        $this->slots = [];
        $this->needsBind = $this->hasQueries = false;

        $node = match ($purpose) {
            'select', 'update', 'group' => $this->projection($body, 'update' === $purpose),
            'include' => $this->navigation($body),
            default => $this->convert($body),
        };

        return new ParsedLambda($node, $this->slots, $this->needsBind, $this->hasQueries);
    }

    /** Finds the closure node in its source file from reflection. */
    private function locate(LambdaSource $source, string $purpose, bool $hasDocument): Expr\ArrowFunction|Expr\Closure
    {
        $file = $this->file = $source->file;
        if ($source->partial) {
            throw new UntranslatableExpression("A partial function application (PHP 8.6) is not a translatable lambda ($file:{$source->startLine})");
        }
        if (!is_file($file)) {
            throw new UntranslatableExpression("Source not found for the closure ($file:{$source->startLine}): closures created by eval() are not supported");
        }

        $expected = 'group' === $purpose ? 2 : 1;
        if ($expected !== \count($source->params) && !($hasDocument && 2 === \count($source->params))) {
            throw new UntranslatableExpression(\sprintf('The lambda must have exactly %d parameter%s (%s:%d)', $expected, 1 === $expected ? '' : 's', $file, $source->startLine));
        }
        $used = $source->used;

        $candidates = $this->finder->find($this->ast($file), static fn (Node $n) => ($n instanceof Expr\ArrowFunction || $n instanceof Expr\Closure)
            && $n->getStartLine() === $source->startLine
            && $n->getEndLine() === $source->endLine
            && array_map(self::name(...), $n->params) === $source->params);
        /** @var list<Expr\ArrowFunction|Expr\Closure> $candidates as filtered above */

        // Several lambdas on the same lines: PHP does not tell their column. The calling operator, the captured variables
        // and the types of the parameters tell them apart, then their order in the query when they are in one chain of calls.
        if (\count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn ($n) => \in_array($this->operator($n), [null, $purpose], true)
                && $this->usedVariables($n) === $used
                && !array_any($n->params, static fn (Node\Param $param, int $i) => !\in_array(self::type($param), [null, $source->types[$i] ?? null], true))));
        }
        $bodies = array_unique(array_map(fn ($n) => $this->printer->prettyPrintExpr($n), $candidates));
        if (1 === \count($bodies)) {
            return $candidates[0];
        }
        $count = \count($candidates);
        if ($count < 2 || !self::inOneChain($candidates)) {
            throw self::ambiguous($source, \count($bodies));
        }

        return $candidates[$source->rank ?? throw new AmbiguousLambda($count)];
    }

    public static function ambiguous(LambdaSource $source, int $count): UntranslatableExpression
    {
        return new UntranslatableExpression(\sprintf('%s lambdas have the same signature on lines %d-%d of %s: put them on separate lines', $count ?: 'No', $source->startLine, $source->endLine, $source->file));
    }

    /** Purpose deduced from `->where(fn...)` / `->select(fn...)`, null when the lambda is not passed directly to an operator. */
    private function operator(Node $lambda): ?string
    {
        $arg = $lambda->getAttribute('parent');
        $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
        if ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier) {
            return 'groupBy' === $call->name->toString() ? ($call->args[0] === $arg ? 'select' : 'group') : self::OPERATORS[$call->name->toString()] ?? null;
        }

        // array_map(fn...): a function of PHP never gives its closure to a query
        return $call instanceof Expr\FuncCall && true === $this->userFunction($call)?->isInternal() ? 'none' : null;
    }

    /**
     * Whether the lambdas are all given to the calls of one chain, `->where(fn...)->where(fn...)`: the query then has them
     * all, in this order.
     *
     * @param list<Expr\ArrowFunction|Expr\Closure> $lambdas in the order of the source
     */
    private static function inOneChain(array $lambdas): bool
    {
        $calls = [];
        foreach ($lambdas as $lambda) {
            $arg = $lambda->getAttribute('parent');
            $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
            if (!$call instanceof Expr\MethodCall) {
                return false;
            }
            $calls[spl_object_id($call)] = $call;
        }
        $left = $calls;
        for ($call = end($calls); $call instanceof Expr\MethodCall; $call = $call->var) {
            unset($left[spl_object_id($call)]);
        }

        return [] === $left;
    }

    /** The type of a parameter as LambdaSource::type() writes it, null when it cannot be compared with the one of reflection. */
    public static function type(Node\Param $param): ?string
    {
        $name = static fn (?Node $type): ?string => match (true) {
            $type instanceof Node\Identifier => 'iterable' === $type->toLowerString() ? null : $type->toLowerString(),
            $type instanceof Node\Name => $type->isSpecialClassName() ? null : $type->toString(),
            default => null,
        };
        $type = $param->type;
        if (null === $type) {
            return '';
        }
        $names = match (true) {
            $type instanceof Node\NullableType => [$name($type->type), 'null'],
            $type instanceof Node\UnionType => array_map($name, $type->types),
            default => [$name($type)],
        };

        return null !== $param->default || \in_array(null, $names, true) ? null : LambdaSource::type(implode('|', $names));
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

    private function projection(Expr $e, bool $update): Expression\Node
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
                $items[$key] = $update ? $this->newValue($item->value) : $this->convert($item->value);
            }

            return new Expression\ArrayLiteral($items);
        }

        return $this->convert($e);
    }

    /** `[...$a->tags, $tag]`: only a document stores lists, the translators of SQL refuse it. */
    private function newList(Expr\Array_ $e): Expression\ListLiteral
    {
        $items = [];
        foreach ($e->items as $item) {
            if (null !== $item->key || $item->byRef) {
                throw $this->untranslatable('A new list has no keys nor references', $e);
            }
            $items[] = [$item->unpack, $item->unpack ? $this->list($item->value) : $this->newValue($item->value)];
        }

        return new Expression\ListLiteral($items);
    }

    /** A list read by a function: a property, or the elements of it that array_filter() keeps. */
    private function list(Expr $e): Expression\Node
    {
        $name = $e instanceof Expr\FuncCall && $e->name instanceof Node\Name ? $e->name->toLowerString() : '';
        if (!$e instanceof Expr\FuncCall || !\in_array($name, ['array_values', 'array_filter'], true)) {
            return $this->convert($e);
        }
        $args = $this->plain($e, 'array_values' === $name ? 1 : 2);

        return 'array_values' === $name ? $this->list($args[0]) : new Expression\Call('filter', [$this->list($args[0]), $this->lambda($args[1])]);
    }

    /**
     * The arguments of a function, without names nor spread.
     *
     * @return list<Expr>
     */
    private function plain(Expr\FuncCall $e, int $count): array
    {
        $args = [];
        foreach ($e->getRawArgs() as $arg) {
            $args[] = $arg instanceof Node\Arg && !$arg->unpack && null === $arg->name ? $arg->value : throw $this->untranslatable('Spread, named and placeholder arguments are not supported', $e);
        }

        return $count === \count($args) ? $args : throw $this->untranslatable("Expected $count argument".(1 === $count ? '' : 's'), $e);
    }

    /** `array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines))`, or the sum of a column or of the elements. */
    private function sum(Expr\FuncCall $e): Expression\Call
    {
        [$list] = $this->plain($e, 1);
        $name = $list instanceof Expr\FuncCall && $list->name instanceof Node\Name ? $list->name->toLowerString() : '';
        if (!$list instanceof Expr\FuncCall || !\in_array($name, ['array_map', 'array_column'], true)) {
            return new Expression\Call('sum', [$this->list($list), new Expression\Lambda(new Expression\Member(\count($this->params), []))]);
        }
        $args = $this->plain($list, 2);
        if ('array_map' === $name) {
            return new Expression\Call('sum', [$this->list($args[1]), $this->lambda($args[0])]);
        }
        $property = $args[1] instanceof Node\Scalar\String_ ? $args[1]->value : throw $this->untranslatable('The property of array_column() must be a literal', $e);

        return new Expression\Call('sum', [$this->list($args[0]), new Expression\Lambda(new Expression\Member(\count($this->params), [$property]))]);
    }

    /** A new value in update(): `new Money($o->total->amount * 2, $o->total->currency)` is computed by the database. */
    private function newValue(Expr $e): Expression\Node
    {
        if (!$e instanceof Expr\New_ || !$e->class instanceof Node\Name || !$this->dependsOnParam($e)) {
            return $this->convert($e);
        }
        $class = $e->class->toString();

        return new Expression\NewObject(class_exists($class) ? $class : throw $this->untranslatable('Unknown class', $e), $this->arguments($e, $this->newValue(...)));
    }

    /**
     * @param (\Closure(Expr): Expression\Node)|null $convert
     *
     * @return array<int|string, Expression\Node>
     */
    private function arguments(Expr\New_|Expr\FuncCall $call, ?\Closure $convert = null): array
    {
        $args = [];
        foreach ($call->args as $i => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef) {
                throw $this->untranslatable('Spread, by-reference and placeholder arguments are not supported', $call);
            }
            $args[$arg->name?->toString() ?? $i] = null === $convert ? $this->convert($arg->value) : $convert($arg->value);
        }

        return $args;
    }

    private function convert(Expr $e): Expression\Node
    {
        $function = $e instanceof Expr\StaticCall || $e instanceof Expr\FuncCall ? $this->databaseFunction($e) : null;
        if (null !== $function) {
            return $function; // even without the entity: its PHP body may do nothing
        }
        if (!$this->dependsOnParam($e)) {
            return $this->local($e);
        }

        if ($e instanceof Expr\ArrayDimFetch && $e->var instanceof Expr\Variable && null !== $this->group && $e->var->name === $this->group['key']) {
            return $e->dim instanceof Node\Scalar\String_ || $e->dim instanceof Node\Scalar\Int_
                ? new Expression\GroupKey($e->dim->value)
                : throw $this->untranslatable('The values of the key of a group are read by a literal', $e);
        }
        if ($e instanceof Expr\Variable && null !== $this->group && \in_array($e->name, $this->group, true)) {
            return $e->name === $this->group['key']
                ? new Expression\GroupKey()
                : throw $this->untranslatable('The rows of a group can only be aggregated: count(), array_sum(), min() or max()', $e);
        }

        return match (true) {
            ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) && self::isMethod($e->var, 'diff') => $this->days($e),
            $e instanceof Expr\PropertyFetch, $e instanceof Expr\NullsafePropertyFetch => $this->member($e),
            $e instanceof Expr\ArrayDimFetch, $e instanceof Expr\Variable => $this->resultValue($e),
            $e instanceof Expr\MethodCall && null !== ($query = $this->subquery($e)) => $query,
            $e instanceof Expr\MethodCall, $e instanceof Expr\NullsafeMethodCall => $this->dateMethod($e),
            $e instanceof BinaryOp && null !== ($position = $this->positionComparedToFalse($e)) => $position,
            $e instanceof BinaryOp\Pipe => $this->convert($this->desugarPipe($e)),
            $e instanceof BinaryOp && isset(self::BINARY[$e::class]) => new Expression\Binary(self::BINARY[$e::class], $this->convert($e->left), $this->convert($e->right)),
            $e instanceof Expr\BooleanNot => new Expression\Not($this->convert($e->expr)),
            $e instanceof Expr\Ternary && null !== $e->if => new Expression\Conditional($this->convert($e->cond), $this->convert($e->if), $this->convert($e->else)),
            $e instanceof Expr\FuncCall => $this->call($e),
            $e instanceof Expr\Array_ => $this->newList($e),
            default => throw $this->untranslatable('Expression cannot be translated to '.$this->language, $e),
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

    /** A function of the application with #[SqlFunction], null for any other one. */
    private function databaseFunction(Expr\StaticCall|Expr\FuncCall $e): ?Expression\DatabaseFunction
    {
        $reflection = $e instanceof Expr\StaticCall ? $this->staticMethod($e) : $this->userFunction($e);
        $attribute = ($reflection?->getAttributes(SqlFunction::class)[0] ?? null)?->newInstance();
        if (null === $reflection || null === $attribute) {
            return null;
        }
        $positions = array_flip(array_map(static fn (\ReflectionParameter $parameter) => $parameter->name, $reflection->getParameters()));
        $args = [];
        foreach ($e->getRawArgs() as $i => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack) {
                throw $this->untranslatable('Spread and placeholder arguments are not supported', $e);
            }
            $args[null === $arg->name ? $i : $positions[$arg->name->toString()] ?? throw $this->untranslatable("Unknown argument {$arg->name}", $e)] = $this->convert($arg->value);
        }
        ksort($args);
        if (!array_is_list($args)) {
            throw $this->untranslatable('An argument is missing before another one', $e);
        }

        if (null !== $attribute->name) {
            if (1 !== preg_match('/^[a-z_][\w$]*(\.[a-z_][\w$]*)?$/i', $attribute->name)) {
                throw $this->untranslatable("\"{$attribute->name}\" is not the name of a function", $e);
            }
            $template = $attribute->name.'('.implode(', ', array_map(static fn (int $i) => '{'.$i.'}', array_keys($args))).')';
        } else {
            $template = "({$attribute->expression})";
        }
        preg_match_all('/\{(\d+)\}/', $template, $used);
        if (array_any($used[1], static fn (string $i) => !isset($args[(int) $i]))) {
            throw $this->untranslatable('The expression of #[SqlFunction] uses an argument that is not given', $e);
        }
        $type = $reflection->getReturnType();

        return new Expression\DatabaseFunction(
            $template,
            $type instanceof \ReflectionNamedType && !\in_array($type->getName(), ['mixed', 'array', 'object', 'iterable'], true) ? $type->getName() : null,
            null === $type || $type->allowsNull(),
            $args,
            $reflection instanceof \ReflectionMethod ? $reflection->class.'::'.$reflection->name : $reflection->name,
        );
    }

    private function staticMethod(Expr\StaticCall $e): ?\ReflectionMethod
    {
        if (!$e->class instanceof Node\Name || !$e->name instanceof Node\Identifier) {
            return null;
        }
        $class = $e->class->toString();
        if (\in_array(strtolower($class), ['self', 'static'], true)) {
            $node = $e;
            do {
                $node = $node->getAttribute('parent');
            } while ($node instanceof Node && !$node instanceof Node\Stmt\ClassLike);
            $class = $node instanceof Node\Stmt\ClassLike ? (string) $node->namespacedName : '';
        }

        return method_exists($class, $e->name->toString()) ? new \ReflectionMethod($class, $e->name->toString()) : null;
    }

    private function userFunction(Expr\FuncCall $e): ?\ReflectionFunction
    {
        if (!$e->name instanceof Node\Name) {
            return null;
        }
        // an unqualified name is first the one of the namespace
        $local = $e->name->getAttribute('namespacedName');
        foreach ([$local instanceof Node\Name ? $local->toString() : '', $e->name->toString()] as $name) {
            if (\function_exists($name)) {
                return new \ReflectionFunction($name);
            }
        }

        return null;
    }

    /** A result of groupBy() that is not an object: `$row['total']` of an array, or the parameter itself of a single value. */
    private function resultValue(Expr\ArrayDimFetch|Expr\Variable $e): Expression\Member
    {
        $variable = $e instanceof Expr\ArrayDimFetch ? $e->var : $e;
        $scope = $variable instanceof Expr\Variable ? array_search($variable->name, array_reverse($this->params, true), true) : false;
        $key = $e instanceof Expr\ArrayDimFetch ? $e->dim : null;
        if (false === $scope || ($e instanceof Expr\ArrayDimFetch && !$key instanceof Node\Scalar\String_ && !$key instanceof Node\Scalar\Int_)) {
            throw $this->untranslatable('Expression cannot be translated to '.$this->language, $e);
        }

        return new Expression\Member($scope, $key instanceof Node\Scalar\String_ || $key instanceof Node\Scalar\Int_ ? [(string) $key->value] : []);
    }

    private static function isMethod(Expr $e, string $name): bool
    {
        return ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) && $e->name instanceof Node\Identifier && $name === $e->name->toString();
    }

    /** `$a->diff($b)->days` */
    private function days(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e): Expression\Call
    {
        $diff = $e->var;
        if (!$diff instanceof Expr\MethodCall && !$diff instanceof Expr\NullsafeMethodCall || !$e->name instanceof Node\Identifier || 'days' !== $e->name->toString()
            || 1 !== \count($diff->getRawArgs()) || !$diff->getRawArgs()[0] instanceof Node\Arg) {
            throw $this->untranslatable('Only the days of a difference can be translated: $a->diff($b)->days', $e);
        }

        return new Expression\Call('days', [$this->convert($diff->var), $this->convert($diff->getRawArgs()[0]->value)]);
    }

    /**
     * A query on another entity whose closures use the current one, null for any other call. Without the entity, a query is
     * a value like another: it runs on its own.
     */
    private function subquery(Expr\MethodCall $e): ?Expression\Subquery
    {
        $calls = [];
        for ($call = $e; $call instanceof Expr\MethodCall; $call = $call->var) {
            $calls[] = [$call->name instanceof Node\Identifier ? $call->name->toString() : '', $call];
        }
        [$name, $from] = $calls[array_key_last($calls)];
        $class = ($from->args[0] ?? null) instanceof Node\Arg ? $from->args[0]->value : null;
        if ('from' !== $name || !$class instanceof Expr\ClassConstFetch || !$class->class instanceof Node\Name || !class_exists($class->class->toString()) || $this->dependsOnParam($from)) {
            return null;
        }
        $function = $calls[0][0];
        if (!\in_array($function, ['any', 'count', 'sum', 'average', 'min', 'max'], true) || 1 !== \count($from->args)) {
            throw $this->untranslatable('A query that depends on the entity ends with any(), count(), sum(), average(), min() or max()', $e);
        }
        $conditions = [];
        $selector = null;
        foreach (array_reverse(\array_slice($calls, 0, -1)) as [$name, $call]) {
            $args = $call->getRawArgs();
            if ([] === $args && $call === $e) {
                continue; // any(), count()
            }
            if (1 !== \count($args) || !$args[0] instanceof Node\Arg || ('where' !== $name && ($call !== $e || 'count' === $name))) {
                throw $this->untranslatable('Only where() can be called on a query that depends on the entity', $e);
            }
            $lambda = $this->lambda($args[0]->value);
            'where' === $name || 'any' === $name ? $conditions[] = $lambda : $selector = $lambda;
        }
        $this->hasQueries = true;
        $this->slot($from->var); // checked when the query runs: it must be the same database

        return new Expression\Subquery($class->class->toString(), $function, $conditions, $selector);
    }

    /** The methods of \DateTimeImmutable: `modify('+1 month')`, `setTimezone($zone)` and `format('Y-m')`. */
    private function dateMethod(Expr\MethodCall|Expr\NullsafeMethodCall $e): Expression\Call
    {
        $name = $e->name instanceof Node\Identifier ? $e->name->toString() : '';
        $args = $e->getRawArgs();
        $arg = 1 === \count($args) && $args[0] instanceof Node\Arg ? $args[0]->value : null;
        if (null === $arg || !\in_array($name, ['modify', 'setTimezone', 'format'], true)) {
            throw $this->untranslatable('Expression cannot be translated to '.$this->language, $e);
        }
        if ('format' === $name) {
            if (!$arg instanceof Node\Scalar\String_) {
                throw $this->untranslatable('The pattern of format() must be a literal', $e);
            }

            return new Expression\Call('format', [$this->convert($e->var), new Expression\Literal($arg->value)]);
        }
        if ($this->dependsOnParam($arg)) {
            throw $this->untranslatable("The argument of $name() must not depend on the entity", $e);
        }
        if ('modify' === $name && $arg instanceof Node\Scalar\String_ && null === Expression\Duration::parse($arg->value)) {
            throw $this->untranslatable("modify() only takes durations in a query, such as '+1 month' or '-2 days 6 hours'", $e);
        }

        return new Expression\Call($name, [$this->convert($e->var), $this->slot($arg)]);
    }

    /** `mb_strpos(...) === false`: the text is not found, which is null in SQL. */
    private function positionComparedToFalse(BinaryOp $e): ?Expression\Binary
    {
        $strict = $e instanceof BinaryOp\Identical || $e instanceof BinaryOp\NotIdentical;
        if (!$strict && !$e instanceof BinaryOp\Equal && !$e instanceof BinaryOp\NotEqual) {
            return null;
        }
        $isFalse = static fn (Expr $x): bool => $x instanceof Expr\ConstFetch && 'false' === $x->name->toLowerString();
        $isPosition = static fn (Expr $x): bool => $x instanceof Expr\FuncCall && $x->name instanceof Node\Name && 'mb_strpos' === $x->name->toLowerString();
        $position = match (true) {
            $isFalse($e->left) && $isPosition($e->right) => $e->right,
            $isFalse($e->right) && $isPosition($e->left) => $e->left,
            default => null,
        };
        if (null === $position) {
            return null;
        }
        if (!$strict) {
            throw $this->untranslatable('In PHP, 0 == false: compare mb_strpos() with === or !==', $e);
        }

        return new Expression\Binary($e instanceof BinaryOp\Identical ? Op::Eq : Op::Neq, $this->convert($position), new Expression\Literal(null));
    }

    /** The body of an include() closure: a path of relations (`$o->user->country`), or an array of paths. */
    private function navigation(Expr $e): Expression\ArrayLiteral
    {
        $paths = [];
        foreach ($e instanceof Expr\Array_ ? array_column($e->items, 'value') : [$e] as $item) {
            $filter = null;
            if ($item instanceof Expr\FuncCall && $item->name instanceof Node\Name && 'array_filter' === $item->name->toLowerString()) {
                [$item, $filter] = $this->filter($item);
            }
            $member = $item instanceof Expr\PropertyFetch || $item instanceof Expr\NullsafePropertyFetch ? $this->member($item) : null;
            if (null === $member || 0 !== $member->scope) {
                throw $this->untranslatable('include() expects a path of relations, such as fn(Order $o) => $o->user, or an array of paths', $e);
            }
            $paths[] = null === $filter ? $member : new Expression\Call('filter', [$member, $filter]);
        }

        return new Expression\ArrayLiteral($paths);
    }

    /**
     * `array_filter($u->orders, fn(Order $o) => $o->amount > 100)`: the condition is the one of the query that loads the
     * collection, so its parameter is the only entity there.
     *
     * @return array{Expr, Expression\Lambda}
     */
    private function filter(Expr\FuncCall $e): array
    {
        $args = $e->getRawArgs();
        $closure = 2 === \count($args) && $args[1] instanceof Node\Arg ? $args[1]->value : null;
        if (!($args[0] ?? null) instanceof Node\Arg || !$closure instanceof Expr\ArrowFunction && !$closure instanceof Expr\Closure || 1 !== \count($closure->params)) {
            throw $this->untranslatable('Expected array_filter($entity->collection, fn(...) => ...)', $e);
        }
        if ($this->dependsOnParam($this->body($closure)) && !\in_array(self::name($closure->params[0]), $this->params, true)) {
            throw $this->untranslatable('The condition of an included collection can only use its own entities', $closure);
        }
        $params = $this->params;
        $this->params = [self::name($closure->params[0])];
        $condition = new Expression\Lambda($this->convert($this->body($closure)));
        $this->params = $params;

        return [$args[0]->value, $condition];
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

    /**
     * `array_any($words, fn(string $w) => str_contains($p->name, $w))`: the parameters of the closure are values of PHP.
     * What its condition captures is computed for each element, in one slot.
     *
     * @param 'any'|'all' $function
     */
    private function each(string $function, Expr $list, Expr $closure): Expression\Each
    {
        if (!$closure instanceof Expr\ArrowFunction && !$closure instanceof Expr\Closure || !\in_array(\count($closure->params), [1, 2], true)) {
            throw $this->untranslatable('Expected a closure receiving an element of the list', $closure);
        }
        $names = array_map(self::name(...), $closure->params);
        if ([] !== array_intersect($names, $this->params)) {
            throw $this->untranslatable('A parameter has the name of another one', $closure);
        }
        $slots = $this->slots;
        $this->slots = [];
        $condition = $this->convert($this->body($closure));
        $captured = $this->slots;
        $this->slots = $slots;
        $slot = $this->slot($list)->slot;
        $values = array_pop($this->slots);
        $this->slots[] = \sprintf(
            'array_map(fn ($__e, $__k) => (fn (array $__v): array => [%s])([%s] + $__v), $__l = (%s), array_keys($__l))',
            implode(', ', $captured),
            implode(', ', array_map(static fn (string $name, string $value) => var_export($name, true)." => $value", $names, \array_slice(['$__e', '$__k'], 0, \count($names)))),
            $values,
        );

        return new Expression\Each($function, $slot, $condition);
    }

    private function call(Expr\FuncCall $e): Expression\Node
    {
        $name = $e->name instanceof Node\Name ? ltrim($e->name->toLowerString(), '\\') : '';
        if (null !== $this->group && [] === $this->params && \in_array($name, ['count', 'array_sum', 'min', 'max'], true)) {
            return $this->aggregate($name, $e);
        }
        if (isset(self::COLLECTION_FUNCTIONS[$name])) {
            $function = self::COLLECTION_FUNCTIONS[$name];
            $args = $e->getRawArgs();
            if (!($args[0] ?? null) instanceof Node\Arg || ('count' === $function) !== (1 === \count($args)) || 2 < \count($args)) {
                throw $this->untranslatable("Expected $name(\$entity->collection".('count' === $function ? ')' : ', fn(...) => ...)'), $e);
            }
            $collection = $args[0]->value;
            if ('count' !== $function && !$this->dependsOnParam($collection)) {
                return $this->each($function, $collection, ($args[1] ?? null) instanceof Node\Arg ? $args[1]->value : throw $this->untranslatable('Expected a closure', $e));
            }
            $isFiltered = $collection instanceof Expr\FuncCall && $collection->name instanceof Node\Name && \in_array($collection->name->toLowerString(), ['array_filter', 'array_values'], true);
            if (!$isFiltered && !$collection instanceof Expr\PropertyFetch && !$collection instanceof Expr\NullsafePropertyFetch) {
                throw $this->untranslatable("The first argument of $name() must be a collection relation", $e);
            }
            $callback = $args[1] ?? null;

            return new Expression\Call($function, null === $callback ? [$this->list($collection)] : [
                $this->list($collection),
                $this->lambda($callback instanceof Node\Arg ? $callback->value : throw $this->untranslatable('Expected a closure', $e)),
            ]);
        }
        if ('array_sum' === $name) {
            return $this->sum($e);
        }
        if ('array_values' === $name) {
            return $this->list($e);
        }
        if ('array_filter' === $name) {
            throw $this->untranslatable('array_filter() leaves holes in the keys, and a stored list has none: write array_values(array_filter(...))', $e);
        }
        $function = self::FUNCTIONS[$name] ?? throw $this->untranslatable(isset(self::BYTE_FUNCTIONS[$name]) ? "$name() counts bytes, and the database characters: use ".self::BYTE_FUNCTIONS[$name].'()' : 'Function cannot be translated to '.$this->language, $e);
        $list = 'in' === $function ? $e->getRawArgs()[1] ?? null : null;
        if ($list instanceof Node\Arg && self::isMethod($list->value, 'toList') && $list->value instanceof Expr\MethodCall && !$this->dependsOnParam($list->value)) {
            // the list of another query: a subquery, when it reads the same database
            $this->hasQueries = true;
            $query = new Expr\StaticCall(new Node\Name\FullyQualified(Query::class), 'lazy', [new Node\Arg($list->value->var)]);

            return new Expression\Call('in', [$this->convert($e->getRawArgs()[0] instanceof Node\Arg ? $e->getRawArgs()[0]->value : throw $this->untranslatable('Expected a value', $e)), $this->slot($query)]);
        }
        $args = array_values($this->arguments($e));
        $offset = $args[2] ?? null;
        if ('position' === $function && null !== $offset && (!$offset instanceof Expression\Literal || !\is_int($offset->value) || 0 > $offset->value)) {
            throw $this->untranslatable('The offset of mb_strpos() must be a positive literal', $e);
        }
        foreach (\in_array($function, ['trim', 'ltrim', 'rtrim', 'substring'], true) ? \array_slice($args, 1) : [] as $option) {
            if (!$option instanceof Expression\Captured && !$option instanceof Expression\Literal) {
                throw $this->untranslatable("Only the first argument of $name() can depend on the entity", $e);
            }
        }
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
        $group = $this->group ?? throw new LogicException('Aggregates are parsed in a group');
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
        if ($e instanceof Expr\UnaryMinus && ($e->expr instanceof Node\Scalar\Int_ || $e->expr instanceof Node\Scalar\Float_)) {
            return new Expression\Literal(-$e->expr->value);
        }
        if ($e instanceof Expr\ConstFetch && \in_array($e->name->toLowerString(), ['true', 'false', 'null'], true)) {
            return new Expression\Literal(\constant($e->name->toLowerString()));
        }

        return $this->slot($e);
    }

    /** A value evaluated in PHP when the query runs. */
    private function slot(Expr $e): Expression\Captured
    {
        $this->needsBind = $this->needsBind || null !== $this->finder->findFirst($e, static fn (Node $n) => ($n instanceof Expr\Variable && 'this' === $n->name)
            || ($n instanceof Node\Name && $n->isSpecialClassName()));

        $this->slots[] = $this->printer->prettyPrintExpr($this->rewriteVariables($e));

        return new Expression\Captured(\count($this->slots) - 1);
    }

    /** $x becomes $__v['x']: the values come from ReflectionFunction::getClosureUsedVariables(). */
    private function rewriteVariables(Expr $e): Expr
    {
        return self::expression(new NodeTraverser(new CloningVisitor(), new VariableRewriter())->traverse([$e])[0]);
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
        return $node instanceof Expr ? $node : throw new LogicException('A rewritten expression is no longer an expression');
    }

    private function untranslatable(string $reason, Node $node): UntranslatableExpression
    {
        $code = $node instanceof Expr ? $this->printer->prettyPrintExpr($node) : $this->printer->prettyPrint([$node]);

        return UntranslatableExpression::at($reason, $code, $this->file, $node->getStartLine());
    }
}
