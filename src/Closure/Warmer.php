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
    private const array OPERATORS = [
        'where' => 'where', 'any' => 'where', 'orderBy' => 'order', 'orderByDescending' => 'order',
        'select' => 'select', 'sum' => 'select', 'min' => 'select', 'max' => 'select', 'average' => 'select',
        'include' => 'include', 'link' => 'include', 'unlink' => 'include', 'update' => 'update', 'groupBy' => 'select',
    ];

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
                foreach ($this->lambdas($file) as [$source, $purpose, $class]) {
                    try {
                        $this->compiler->warm($source, $purpose, $class);
                        ++$compiled;
                    } catch (UntranslatableExpression|MappingException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
            }
        }

        return ['compiled' => $compiled, 'errors' => $errors];
    }

    /** @return iterable<string> */
    private static function files(string $path): iterable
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
     * The query closures of a file, with their purpose and entity.
     *
     * @return iterable<array{LambdaSource, 'where'|'order'|'select'|'include'|'update'|'group', class-string}>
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
            $operator = $call->name->toString();
            $position = array_search($arg, $call->args, true);
            $purpose = 'groupBy' === $operator && 1 === $position ? 'group' : self::OPERATORS[$operator];
            // the entity is the type of the parameter, or for the result of groupBy(), of the key closure parameter
            $first = $call->args[0] ?? null;
            $typed = 'group' === $purpose ? ($first instanceof Node\Arg ? $first->value : null) : $lambda;
            $type = $typed instanceof Expr\ArrowFunction || $typed instanceof Expr\Closure ? ($typed->params[0] ?? null)?->type : null;
            $class = $type instanceof Node\Name ? $type->toString() : null;
            if (null === $class || !class_exists($class) || [] === new \ReflectionClass($class)->getAttributes(Entity::class)) {
                continue;
            }
            $params = [];
            foreach ($lambda->params as $param) {
                $params[] = $param->var instanceof Expr\Variable && \is_string($param->var->name) ? $param->var->name : '';
            }

            yield [new LambdaSource($file, $lambda->getStartLine(), $lambda->getEndLine(), $params, $parser->usedVariables($lambda)), $purpose, $class];
        }
    }
}
