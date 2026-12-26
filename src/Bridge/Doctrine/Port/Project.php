<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Eyrie\Bridge\Doctrine\QueryTranslator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;

/**
 * The PHP code of an application that uses Doctrine, read as a whole.
 *
 * @internal
 */
final class Project
{
    /** @var array<string, Source> by path */
    public readonly array $sources;
    /** @var array<string, Stmt\ClassLike> by name, in lower case */
    public readonly array $classes;
    /** @var array<string, Stmt\ClassMethod|Stmt\Function_> by `class::method` or name, in lower case */
    public readonly array $methods;
    public readonly EntityManagerInterface $doctrine;
    public readonly QueryTranslator $translator;
    public readonly Access $access;
    /** @var array<string, Plan> */
    private array $plans = [];
    /** @var array<string, true> the methods whose query builder other code still needs */
    public array $kept = [];
    /** @var array<string, true> the repositories of the project whose find(), findBy()... are called, in lower case */
    public array $finders = [];
    /** @var array<string, list<Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall>>|null */
    private ?array $calls = null;
    /** @var list<class-string>|null */
    private ?array $entities = null;

    /** @param iterable<Source> $sources */
    public function __construct(iterable $sources, public readonly Types $types, bool $isPostgres = true)
    {
        $files = $classes = $methods = [];
        foreach ($sources as $source) {
            $files[$source->path] = $source;
            new NodeTraverser(new ParentConnectingVisitor())->traverse($source->stmts);
            foreach (new NodeFinder()->findInstanceOf($source->stmts, Stmt\ClassLike::class) as $class) {
                $name = strtolower((string) Access::nameOf($class));
                if ('' === $name) {
                    continue;
                }
                $classes[$name] = $class;
                foreach ($class->getMethods() as $method) {
                    $methods[$name.'::'.$method->name->toLowerString()] = $method;
                }
            }
            foreach (new NodeFinder()->findInstanceOf($source->stmts, Stmt\Function_::class) as $function) {
                $methods[strtolower($function->namespacedName?->toString() ?? $function->name->toString())] = $function;
            }
        }
        [$this->sources, $this->classes, $this->methods] = [$files, $classes, $methods];

        $configuration = new Configuration();
        $configuration->setMetadataDriverImpl(new AttributeDriver([]));
        $configuration->enableNativeLazyObjects(true);
        // only the version is read: no server is needed
        $this->doctrine = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '16'], $configuration), $configuration);
        $this->translator = new QueryTranslator($this->doctrine, $isPostgres);
        $this->access = new Access($this);
    }

    /** @return list<class-string> */
    public function entities(): array
    {
        return $this->entities ??= array_values(array_filter(array_map(static fn (Stmt\ClassLike $class) => (string) Access::nameOf($class), array_values($this->classes)), fn (string $class) => class_exists($class) && $this->isEntity($class)));
    }

    public function isEntity(string $class): bool
    {
        return class_exists($class) && !enum_exists($class) && !$this->doctrine->getMetadataFactory()->isTransient($class);
    }

    public function source(Node $node): Source
    {
        $file = $node->getAttribute(Source::FILE);

        return $this->sources[\is_string($file) ? $file : ''];
    }

    public function plan(string $method): Plan
    {
        if (!isset($this->plans[$method])) {
            $this->plans[$method] = new Plan(); // a method that calls itself
            $this->plans[$method] = new Queries($this)->plan($this->methods[$method]);
        }

        return $this->plans[$method];
    }

    /** The query that a method returns, once converted. */
    public function returned(string $method): ?Builder
    {
        return isset($this->kept[$method]) ? null : $this->plan($method)->returned;
    }

    /**
     * The calls of a method in the project.
     *
     * @return list<Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall>
     */
    public function calls(Stmt\ClassMethod $method): array
    {
        if (null === $this->calls) {
            $this->calls = [];
            foreach ($this->sources as $source) {
                foreach (new NodeFinder()->find($source->stmts, static fn (Node $node) => $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\NullsafeMethodCall) as $call) {
                    if (($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall || $call instanceof Expr\NullsafeMethodCall) && null !== $key = $this->access->method($call)) {
                        $this->calls[$key][] = $call;
                    }
                }
            }
        }

        return $this->calls[strtolower(Access::nameOf(Access::around($method, Stmt\ClassLike::class)).'::'.$method->name->toString())] ?? [];
    }

    /** Converts the queries of the project, and the way it receives the entity manager. */
    public function convert(): void
    {
        do {
            $this->plans = $this->finders = [];
            $this->access->reset();
            $needs = [];
            foreach (array_keys($this->methods) as $method) {
                $needs += $this->plan($method)->needs;
            }
            $count = \count($this->kept);
            $this->kept += $needs;
        } while ($count !== \count($this->kept));

        $rewriter = new Rewriter();
        foreach ($this->plans as $method => $plan) {
            $rewriter->add($plan);
            array_map($this->access->use(...), $plan->holders);
            if (null !== $plan->returned) {
                $rewriter->returned($this->methods[$method], $plan->returned->query->getRootEntities()[0] ?? 'object');
            }
        }
        $injections = new Injections($this);
        foreach ($this->sources as $source) {
            $rewriter->apply($source);
            $injections->apply($source);
        }
        $injections->paginators($this->sources);
    }
}
