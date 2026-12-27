<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Exception\MappingException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Mapping\Entity;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * Translates the query closures of the source code into the cache, before deployment: the first request
 * using a closure then finds it compiled. Closures that cannot be translated are reported, which also
 * makes the warmer a check of every query for CI.
 *
 * Only closures written directly as arguments of a query operator, whose parameter is typed with an
 * entity, are found: a closure stored in a variable first is translated when it first runs.
 *
 * @internal
 */
final readonly class Warmer
{
    /** Query operator => purpose of its closure */
    public const array OPERATORS = [
        'where' => 'where', 'any' => 'where', 'orderBy' => 'order', 'orderByDescending' => 'order',
        'select' => 'select', 'sum' => 'select', 'min' => 'select', 'max' => 'select', 'average' => 'select',
        'include' => 'include', 'link' => 'include', 'unlink' => 'include', 'upsert' => 'include', 'insertMissing' => 'include', 'update' => 'update', 'groupBy' => 'select',
    ];

    /** @param LambdaCompiler<covariant array<string, mixed>> $compiler */
    public function __construct(private LambdaCompiler $compiler)
    {
    }

    /**
     * @param iterable<string> $paths PHP files or directories, searched recursively; vendor directories are skipped
     *
     * @return array{compiled: int, errors: list<string>}
     */
    public function warm(iterable $paths): array
    {
        $compiled = 0;
        $errors = [];
        foreach ($paths as $path) {
            foreach (self::files($path) as $file) {
                foreach ($this->translate($file) as [$line, $error]) {
                    if (null === $error) {
                        ++$compiled;
                    } else {
                        $errors[] = str_contains($error, $file) ? $error : "$error ($file:$line)";
                    }
                }
            }
        }

        return ['compiled' => $compiled, 'errors' => $errors];
    }

    /**
     * Translates the closures of a file: for each one, by position in the file, its line and why it cannot be translated.
     *
     * @return iterable<int, array{int, string|null}>
     */
    public function translate(string $file): iterable
    {
        foreach ($this->lambdas($file) as $position => [$source, $purpose, $class, $grouping, $single]) {
            $error = null;
            try {
                $this->compiler->warm($source, $purpose, $class, $grouping, $single);
            } catch (UntranslatableExpression|MappingException|\Error $e) { // \Error: an attribute of the entity with a wrong argument
                $error = $e->getMessage();
            }

            yield $position => [$source->startLine, $error];
        }
    }

    /** @return iterable<string> */
    public static function files(string $path): iterable
    {
        if (is_file($path)) {
            yield $path;

            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension() && !str_contains($file->getPathname(), \DIRECTORY_SEPARATOR.'vendor'.\DIRECTORY_SEPARATOR)) {
                yield $file->getPathname();
            }
        }
    }

    /**
     * The query closures of a file by position, with their purpose and entity, and for the result of a groupBy() and the ones after it, its closures.
     *
     * @return iterable<int, array{LambdaSource, 'where'|'order'|'select'|'include'|'update'|'group', class-string, array{LambdaSource, LambdaSource}|null, bool}>
     */
    private function lambdas(string $file): iterable
    {
        try {
            $ast = new ParserFactory()->createForHostVersion()->parse((string) file_get_contents($file)) ?? [];
        } catch (Error) {
            return; // not parsable by this PHP version: its closures cannot run here either
        }
        $ast = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor())->traverse($ast);
        $parser = new LambdaParser();

        foreach (new NodeFinder()->find($ast, static fn (Node $n) => $n instanceof Expr\ArrowFunction || $n instanceof Expr\Closure) as $lambda) {
            \assert($lambda instanceof Expr\ArrowFunction || $lambda instanceof Expr\Closure);
            $arg = $lambda->getAttribute('parent');
            $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
            if (!$call instanceof Expr\MethodCall || !$call->name instanceof Node\Identifier || !isset(self::OPERATORS[$call->name->toString()])) {
                continue;
            }
            if (self::dependsOnOuterClosure($lambda, $parser->usedVariables($lambda))) {
                continue; // part of the closure around it: see Expression\Subquery
            }
            $operator = $call->name->toString();
            $position = array_search($arg, $call->args, true);
            $purpose = 'groupBy' === $operator && 1 === $position ? 'group' : self::OPERATORS[$operator];
            // the entity is the type of the parameter, or for the result of groupBy(), of the key closure parameter
            $groupBy = 'group' === $purpose ? $call : (\in_array($purpose, ['where', 'order'], true) ? self::groupBy($call->var) : null);
            $grouping = null === $groupBy ? [] : array_values(array_filter(array_map(static fn ($arg) => $arg instanceof Node\Arg ? $arg->value : null, $groupBy->args), static fn ($value) => $value instanceof Expr\ArrowFunction || $value instanceof Expr\Closure));
            if (null !== $groupBy && 2 !== \count($grouping)) {
                continue;
            }
            $type = (($grouping[0] ?? $lambda)->params[0] ?? null)?->type;
            $class = $type instanceof Node\Name ? $type->toString() : null;
            if (null === $class || !class_exists($class) || [] === new \ReflectionClass($class)->getAttributes(Entity::class)) {
                continue;
            }
            $source = static fn (Expr\ArrowFunction|Expr\Closure $closure) => new LambdaSource(
                $file,
                $closure->getStartLine(),
                $closure->getEndLine(),
                array_map(static fn (Node\Param $param) => $param->var instanceof Expr\Variable && \is_string($param->var->name) ? $param->var->name : '', array_values($closure->params)),
                $parser->usedVariables($closure),
                types: array_map(static fn (Node\Param $param) => LambdaParser::type($param) ?? '', array_values($closure->params)),
            );

            yield $lambda->getStartFilePos() => [$source($lambda), $purpose, $class, 2 !== \count($grouping) ? null : [$source($grouping[0]), $source($grouping[1])], 'select' === $purpose && !\in_array($operator, ['select', 'groupBy'], true)];
        }
    }

    /**
     * Whether a closure uses the entity received by a closure around it.
     *
     * @param list<string> $used
     */
    private static function dependsOnOuterClosure(Node $lambda, array $used): bool
    {
        while (($lambda = $lambda->getAttribute('parent')) instanceof Node) {
            foreach ($lambda instanceof Expr\ArrowFunction || $lambda instanceof Expr\Closure ? $lambda->params : [] as $param) {
                if ($param->var instanceof Expr\Variable && \in_array($param->var->name, $used, true)
                    && $param->type instanceof Node\Name && class_exists($param->type->toString()) && [] !== new \ReflectionClass($param->type->toString())->getAttributes(Entity::class)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The groupBy() called before an operator: `->groupBy(...)->where(...)`. */
    private static function groupBy(Expr $query): ?Expr\MethodCall
    {
        while ($query instanceof Expr\MethodCall) {
            if ($query->name instanceof Node\Identifier && 'groupBy' === $query->name->toString()) {
                return $query;
            }
            $query = $query->var;
        }

        return null;
    }
}
