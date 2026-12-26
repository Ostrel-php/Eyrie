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
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\InverseSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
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
    public readonly Includes $includes;
    /** @var array<string, Plan> */
    private array $plans = [];
    /** @var array<string, string> the methods whose query builder other code still needs, with the reason */
    public array $kept = [];
    /** @var array<string, true> the repositories of the project whose find(), findBy()... are called, in lower case */
    public array $finders = [];
    /** @var array<string, list<Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall|Expr\New_>>|null */
    private ?array $calls = null;
    /** @var list<class-string>|null */
    private ?array $entities = null;

    public readonly ?Templates $templates;

    /**
     * @param iterable<Source> $sources
     * @param list<string>     $templates the directories of the templates of Twig
     * @param string|null      $recorded  the file of LazyLoadRecorder
     */
    public function __construct(iterable $sources, public readonly Types $types, bool $isPostgres = true, array $templates = [], private readonly ?string $recorded = null)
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
        $this->includes = new Includes($this);
        $this->templates = [] !== $templates && class_exists(\Twig\Environment::class) ? new Templates($this, $templates) : null;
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

    /** Why a method still has to return a query builder. */
    public function needs(Stmt\ClassMethod|Stmt\Function_ $function): ?string
    {
        $method = array_search($function, $this->methods, true);

        return false === $method ? null : $this->kept[$method] ?? null;
    }

    /** The query that a method returns, once converted. */
    public function returned(string $method): ?Builder
    {
        return isset($this->kept[$method]) ? null : $this->plan($method)->returned;
    }

    /**
     * The calls of a method in the project.
     *
     * @return list<Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall|Expr\New_>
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
                foreach (new NodeFinder()->findInstanceOf($source->stmts, Expr\New_::class) as $new) {
                    if ($new->class instanceof Node\Name && null !== $key = $this->access->declared(Source::name($new->class), '__construct')) {
                        $this->calls[$key][] = $new;
                    }
                }
            }
        }

        return $this->calls[strtolower(Access::nameOf(Access::around($method, Stmt\ClassLike::class)).'::'.$method->name->toString())] ?? [];
    }

    /**
     * The code that loads an entity at a line of a file.
     *
     * @return array{Expr, class-string}|null
     */
    public function loadAt(string $file, int $line): ?array
    {
        $found = null;
        foreach (isset($this->sources[$file]) ? array_keys($this->methods) : [] as $method) {
            $loads = $this->plan($method)->loads;
            foreach ($loads as $expr) {
                if ($file === $expr->getAttribute(Source::FILE) && $expr->getStartLine() <= $line && $line <= $expr->getEndLine() && (null === $found || $expr->getEndLine() - $expr->getStartLine() < $found[0]->getEndLine() - $found[0]->getStartLine())) {
                    $found = [$expr, $loads[$expr][0]];
                }
            }
        }

        return $found;
    }

    /** The last statement that starts before the end of a line. */
    public function statementAt(string $file, int $line): ?Stmt
    {
        $source = $this->sources[$file] ?? null;
        $stmts = null === $source ? [] : new NodeFinder()->find($source->stmts, static fn (Node $node) => $node instanceof Stmt && !$node instanceof Stmt\ClassLike && !$node instanceof Stmt\Namespace_ && $node->getStartLine() <= $line && $line <= $node->getEndLine());
        $stmt = array_last($stmts);

        return $stmt instanceof Stmt ? $stmt : null;
    }

    /** Whether `ON DELETE CASCADE` deletes the entities of a relation. */
    public function isDeletedByDatabase(AssociationMapping $relation): bool
    {
        $mapping = $relation instanceof InverseSideMapping ? $this->doctrine->getClassMetadata($relation->targetEntity)->associationMappings[$relation->mappedBy] ?? null : null;

        return $mapping instanceof ToOneOwningSideMapping && 'CASCADE' === strtoupper((string) ($mapping->joinColumns[0]->onDelete ?? ''));
    }

    /**
     * The names of the fields of the forms that a method creates.
     *
     * @return list<string>
     */
    public function fields(Stmt\ClassMethod|Stmt\Function_ $function): array
    {
        $fields = [];
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($function->stmts ?? [], Expr\ClassConstFetch::class) as $constant) {
            $build = $this->methods[strtolower(Access::className($constant) ?? '').'::buildform'] ?? null;
            foreach ($finder->findInstanceOf(null === $build ? [] : [$build], Expr\MethodCall::class) as $call) {
                $name = $call->name instanceof Node\Identifier && 'add' === $call->name->toString() && ($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : null;
                if ($name instanceof Node\Scalar\String_) {
                    $fields[] = $name->value;
                }
            }
        }

        return $fields;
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

        $flow = new Flow($this);
        $flow->run();
        $this->includes->read($flow);
        if (null !== $this->recorded) {
            $this->includes->recorded($this->recorded);
        }
        // the queries are written again, with the relations that the code reads
        $this->plans = $this->finders = [];
        $this->access->reset();

        $rewriter = new Rewriter();
        foreach (array_keys($this->methods) as $method) {
            $plan = $this->plan($method);
            $rewriter->add($plan);
            array_walk($plan->holders, $this->access->use(...));
            if (null !== $plan->returned) {
                $rewriter->returned($this->methods[$method], $plan->returned->query->getRootEntities()[0] ?? 'object');
            }
        }
        $rewriter->add($this->includes->plan);
        $writes = new Writes($this, $flow);
        $written = [];
        foreach (array_keys($this->methods) as $method) {
            $written[] = $plan = $writes->plan($method);
            $plan->forget($this->methods[$method], $this, $this->plan($method));
            $rewriter->add($plan);
            array_map($this->access->use(...), $plan->holders);
        }
        $plans = [...array_map($this->plan(...), array_keys($this->methods)), ...$written];
        $rewriter->add(new Arguments($this)->plan($plans));
        $comparisons = new Comparisons($this, $flow);
        $entities = new Entities($this);
        $collections = new Collections($this, $plans, $flow);
        foreach ($this->sources as $source) {
            $rewriter->add($collections->plan($source));
            $rewriter->add($comparisons->plan($source));
            $rewriter->add($entities->plan($source));
        }
        $injections = new Injections($this);
        $attributes = new Attributes($this);
        $conflicts = new Conflicts($this->types);
        foreach ($this->sources as $source) {
            $rewriter->apply($source);
            $collections->types($source);
        }
        foreach ($this->sources as $source) {
            $injections->apply($source);
            $attributes->apply($source);
            $conflicts->apply($source);
        }
        $injections->paginators($this->sources);
        foreach ($this->sources as $source) {
            $attributes->repositories($source);
        }
    }
}
