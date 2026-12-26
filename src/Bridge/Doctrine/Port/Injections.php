<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ObjectRepository;
use Eyrie\Database;
use Eyrie\FindsEntities;
use Eyrie\Results;
use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Gives the database to the converted code: it takes the place of the entity manager that nothing uses any more, and the
 * repositories lose their parent class.
 *
 * @internal
 */
final readonly class Injections
{
    private const array REPOSITORIES = [EntityRepository::class, 'Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository', 'Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepositoryProxy'];

    private NodeFinder $finder;

    public function __construct(private Project $project)
    {
        $this->finder = new NodeFinder();
    }

    /** Once the queries of a file are converted. */
    public function apply(Source $source): void
    {
        foreach ($this->finder->findInstanceOf($source->stmts, Stmt\ClassLike::class) as $class) {
            if (null === Access::nameOf($class) || !isset($this->project->classes[strtolower((string) Access::nameOf($class))])) {
                continue;
            }
            $this->arguments($class);
            if ($class instanceof Stmt\Class_ && $this->isRepository($class)) {
                $this->repository($class);
            } else {
                $this->properties($class);
            }
        }
    }

    /**
     * Replaces the type of the paginators, once the code creates none.
     *
     * @param iterable<Source> $sources
     */
    public function paginators(iterable $sources): void
    {
        $isPaginator = static fn (?Node $name) => $name instanceof Name && Queries::PAGINATOR_CLASS === Source::name($name);
        foreach ($sources as $source) {
            if (null !== $this->finder->findFirst($source->stmts, static fn (Node $node) => $node instanceof Expr\New_ && $isPaginator($node->class))) {
                return;
            }
        }
        $isNullable = static fn (?Node $type) => $type instanceof Node\NullableType && $isPaginator($type->type);
        $results = new Name\FullyQualified(Results::class);
        foreach ($sources as $source) {
            foreach ($this->finder->find($source->stmts, static fn (Node $node) => $node instanceof Node\FunctionLike || $node instanceof Stmt\Property) as $node) {
                foreach ($node instanceof Stmt\Property ? [$node] : ($node instanceof Node\FunctionLike ? $node->getParams() : []) as $typed) {
                    if ($isPaginator($typed->type) || $isNullable($typed->type)) {
                        $typed->type = $isNullable($typed->type) ? new Node\NullableType($results) : $results;
                    }
                }
                if (($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) && ($isPaginator($node->returnType) || $isNullable($node->returnType))) {
                    $node->returnType = $isNullable($node->returnType) ? new Node\NullableType($results) : $results;
                    $doc = $node->getDocComment();
                    null === $doc || $node->setDocComment(new Doc((string) preg_replace('/\bPaginator\b/', 'Results', $doc->getText())));
                }
            }
        }
    }

    /** The entity managers and the databases given to the methods and to the closures. */
    private function arguments(Stmt\ClassLike $class): void
    {
        foreach ($this->finder->findInstanceOf([$class], Node\FunctionLike::class) as $function) {
            if (null !== $name = $this->name($function)) {
                $this->insert($function, new Param(new Expr\Variable($name), type: new Name\FullyQualified(Database::class)));
            }
            foreach ($function->getParams() as $param) {
                $name = $param->isPromoted() ? null : $this->name($param);
                if (null === $name || !$param->var instanceof Expr\Variable) {
                    continue;
                }
                if ($this->isRead($function->getStmts() ?? [], $param->var)) {
                    $this->insert($function, new Param(new Expr\Variable($name), type: new Name\FullyQualified(Database::class)));
                } else {
                    [$param->var, $param->type] = [new Expr\Variable($name), self::database($param->type)];
                }
            }
        }
    }

    private function properties(Stmt\ClassLike $class): void
    {
        $added = $this->name($class);
        foreach (Access::properties($class) as $property => $holder) {
            $name = $this->name($holder);
            if (null === $name) {
                continue;
            }
            if (0 === ($holder->flags & Modifiers::PRIVATE) || $this->isPropertyRead($class, $property)) {
                $added = $name;
            } elseif ($holder instanceof Param) {
                [$holder->var, $holder->type] = [new Expr\Variable($name), self::database($holder->type)];
            } else {
                $holder->type = self::database($holder->type);
                $holder->props[0]->name = new Node\VarLikeIdentifier($name);
                $this->renameAssigned($class, $property, $name);
            }
        }
        if (null !== $added) {
            $this->inject($class, $added);
        }
        $this->removeUnused($class);
    }

    /** `$this->em = $em` in the constructor. */
    private function renameAssigned(Stmt\ClassLike $class, string $property, string $name): void
    {
        $constructor = $class->getMethod('__construct');
        foreach ($this->finder->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class) as $assign) {
            if (!self::isProperty($assign->var, $property)) {
                continue;
            }
            $assign->var = new Expr\PropertyFetch(new Expr\Variable('this'), $name);
            foreach ($constructor->params ?? [] as $param) {
                if ($assign->expr instanceof Expr\Variable && $param->var instanceof Expr\Variable && $param->var->name === $assign->expr->name) {
                    $assign->expr = new Expr\Variable($name);
                    if ($this->isRead($constructor->stmts ?? [], $param->var)) {
                        $this->insert($constructor ?? throw new \LogicException(), new Param(new Expr\Variable($name), type: new Name\FullyQualified(Database::class)));
                    } else {
                        [$param->var, $param->type] = [new Expr\Variable($name), self::database($param->type)];
                    }
                    break;
                }
            }
        }
    }

    /** The private repositories that the constructor still reads from a manager, and that nothing uses any more. */
    private function removeUnused(Stmt\ClassLike $class): void
    {
        foreach (Access::properties($class) as $name => $property) {
            if (!$property instanceof Stmt\Property || !$property->isPrivate() || !$property->type instanceof Name || !Access::isRepositoryClass(Source::name($property->type)) || $this->isPropertyRead($class, $name)) {
                continue;
            }
            $constructor = $class->getMethod('__construct');
            $isAssigned = static fn (Stmt $stmt) => $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign && self::isProperty($stmt->expr->var, $name);
            if (null === $constructor || !array_any($constructor->stmts ?? [], $isAssigned)) {
                continue;
            }
            $constructor->stmts = array_values(array_filter($constructor->stmts ?? [], static fn (Stmt $stmt) => !$isAssigned($stmt)));
            $class->stmts = array_values(array_filter($class->stmts, static fn (Stmt $stmt) => $stmt !== $property));
        }
        $this->removeManager($class->getMethod('__construct'));
    }

    /** A manager given to the constructor for the only sake of reading a repository. */
    private function removeManager(?Stmt\ClassMethod $constructor): void
    {
        if (null === $constructor) {
            return;
        }
        $constructor->params = array_values(array_filter($constructor->params, fn (Param $param) => $param->isPromoted() || !$param->type instanceof Name || !$param->var instanceof Expr\Variable
            || !is_a(Source::name($param->type), \Doctrine\Persistence\ObjectManager::class, true) || $this->isRead($constructor->stmts ?? [], $param->var)));
    }

    private function repository(Stmt\Class_ $class): void
    {
        $name = (string) Access::nameOf($class);
        $isUsed = isset($this->project->finders[strtolower($name)]);
        $entity = $this->project->access->entityOf($name);
        $needs = null !== $this->name($class);
        if (null === $entity || $this->isLeft($class)) {
            if ($needs && null === $class->getMethod('__construct')) {
                $this->construct($class, $entity);
            } elseif ($needs) {
                $this->inject($class, 'db');
            }

            return;
        }
        $class->extends = null;
        $this->forgetParent($class);
        $class->implements = array_values(array_filter($class->implements, static fn (Name $interface) => !is_a(Source::name($interface), ObjectRepository::class, true) && !str_starts_with(Source::name($interface), 'Doctrine\\')));
        $constructor = $class->getMethod('__construct');
        if (null !== $constructor) {
            $constructor->stmts = array_values(array_filter($constructor->stmts ?? [], static fn (Stmt $stmt) => !($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\StaticCall && $stmt->expr->class instanceof Name && 'parent' === $stmt->expr->class->toString())));
            $constructor->params = array_values(array_filter($constructor->params, fn (Param $param) => $param->isPromoted() || !$param->type instanceof Name || !$param->var instanceof Expr\Variable
                || !str_starts_with(Source::name($param->type), 'Doctrine\\') || $this->isRead($constructor->stmts ?? [], $param->var)));
        }
        if ($needs || $isUsed) {
            $this->inject($class, 'db', true);
        } elseif (null !== $constructor && [] === $constructor->params && [] === $constructor->stmts) {
            $class->stmts = array_values(array_filter($class->stmts, static fn (Stmt $stmt) => $stmt !== $constructor));
        }
        $short = new \ReflectionClass($entity)->getShortName();
        if ($isUsed) {
            $uses = new Stmt\TraitUse([new Name\FullyQualified(FindsEntities::class)]);
            $uses->setDocComment(new Doc("/** @use FindsEntities<$short> */"));
            $constant = new Stmt\ClassConst([new Node\Const_('ENTITY', new Expr\ClassConstFetch(new Name\FullyQualified($entity), 'class'))], Modifiers::PRIVATE, type: new Identifier('string'));
            array_unshift($class->stmts, $uses, $constant);
        }
        self::undocument($class);
    }

    /**
     * The constructor of a repository that only Doctrine created.
     *
     * @param class-string|null $entity
     */
    private function construct(Stmt\Class_ $class, ?string $entity): void
    {
        $this->inject($class, 'db');
        $constructor = $class->getMethod('__construct') ?? throw new \LogicException('The constructor has just been added');
        $manager = new Expr\Variable('em');
        $metadata = new Expr\Variable('class');
        $params = [new Param($manager, type: new Name\FullyQualified(EntityManagerInterface::class))];
        if (null === $entity) {
            $params[] = new Param($metadata, type: new Name\FullyQualified(ClassMetadata::class));
        } else {
            $metadata = new Expr\MethodCall($manager, 'getClassMetadata', [new Node\Arg(new Expr\ClassConstFetch(new Name\FullyQualified($entity), 'class'))]);
        }
        $constructor->params = [...$params, ...$constructor->params];
        $constructor->stmts = [new Stmt\Expression(new Expr\StaticCall(new Name('parent'), '__construct', [new Node\Arg($manager), new Node\Arg($metadata)]))];
        Source::keep($constructor, null, 'Doctrine cannot create this repository any more: declare it as a service, and inject it in place of getRepository()');
    }

    /** Removes the types that the documentation of a repository gives to its parent. */
    private function forgetParent(Stmt\Class_ $class): void
    {
        $doc = $class->getDocComment();
        $lines = null === $doc ? [] : explode("\n", $doc->getText());
        $tag = '/@(?:phpstan-|psalm-|template-)?(?:extends|implements)\s+\\\\?(?:\w+\\\\)*(?:Service)?(?:Entity|Object)\w*Repository\w*\s*<.*>/';
        $kept = 1 === \count($lines) ? (string) preg_replace($tag, '', $lines[0]) : implode("\n", array_filter($lines, static fn (string $line) => 1 !== preg_match($tag, $line)));
        if (null === $doc || $kept === $doc->getText()) {
            return;
        }
        $comments = array_filter($class->getComments(), static fn (Comment $comment) => $comment !== $doc);
        $class->setAttribute('comments', 1 === preg_match('/\w/', $kept) ? [...$comments, new Doc($kept)] : array_values($comments));
    }

    /** Whether a repository still uses what its parent gives. */
    private function isLeft(Stmt\Class_ $class): bool
    {
        if (!$class->extends instanceof Name || !\in_array(Source::name($class->extends), self::REPOSITORIES, true)) {
            return true;
        }
        $name = (string) Access::nameOf($class);
        if (array_any($this->project->classes, static fn (Stmt\ClassLike $other) => $other instanceof Stmt\Class_ && $other->extends instanceof Name && Source::name($other->extends) === $name)) {
            return true;
        }
        foreach ($this->project->sources as $source) {
            $isCalled = fn (Node $node) => ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Identifier && [$name] === $this->project->types->classes($node->var) && self::isInherited($class, $name, $node->name->toString());
            if (null !== $this->finder->findFirst($source->stmts, $isCalled)) {
                return true;
            }
        }

        return null !== $this->finder->findFirst($class->stmts, static function (Node $node) use ($class, $name): bool {
            if ($node instanceof Expr\StaticCall && $node->class instanceof Name && 'parent' === $node->class->toString()) {
                return !$node->name instanceof Identifier || '__construct' !== $node->name->toString();
            }
            if ($node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && 'this' === $node->var->name && $node->name instanceof Identifier) {
                return \in_array($node->name->toString(), ['_em', '_class', '_entityName'], true);
            }
            if (!$node instanceof Expr\MethodCall || !$node->var instanceof Expr\Variable || 'this' !== $node->var->name || !$node->name instanceof Identifier) {
                return false;
            }

            return self::isInherited($class, $name, $node->name->toString());
        });
    }

    /** Whether Doctrine gives a method to a repository, and the trait of the finders does not. */
    private static function isInherited(Stmt\Class_ $class, string $name, string $method): bool
    {
        return null === $class->getMethod($method) && !isset(Finders::METHODS[strtolower($method)])
            && (!method_exists($name, $method) || str_starts_with(new \ReflectionMethod($name, $method)->getDeclaringClass()->getName(), 'Doctrine\\'));
    }

    /** Removes what the docblock says of the parent class. */
    private static function undocument(Stmt\Class_ $class): void
    {
        $doc = $class->getDocComment();
        if (null === $doc) {
            return;
        }
        $lines = preg_split('/\R/', $doc->getText()) ?: [];
        $kept = array_values(array_filter($lines, static fn (string $line) => 1 !== preg_match('/^\s*\*\s*@((template-)?extends\s|method\s.*\b(find|findAll|findBy\w*|findOneBy\w*|count\w*)\()/', $line)));
        for ($i = \count($kept) - 2; 0 < $i && 1 === preg_match('/^\s*\*\s*$/', $kept[$i]); --$i) {
            unset($kept[$i]);
        }
        $comments = $class->getComments();
        array_pop($comments);
        $class->setAttribute('comments', 2 < \count($kept) || (1 === \count($lines) && 1 === \count($kept)) ? [...$comments, new Doc(implode("\n", $kept))] : $comments);
    }

    private function inject(Stmt\ClassLike $class, string $name, bool $isFirst = false): void
    {
        $param = new Param(new Expr\Variable($name), type: new Name\FullyQualified(Database::class), flags: Access::flags($class));
        $constructor = $class->getMethod('__construct');
        if (null !== $constructor) {
            if ($isFirst) {
                array_unshift($constructor->params, $param);
            } else {
                $this->insert($constructor, $param);
            }

            return;
        }
        $position = 0;
        foreach (array_values($class->stmts) as $i => $stmt) {
            $position = $stmt instanceof Stmt\TraitUse || $stmt instanceof Stmt\ClassConst || $stmt instanceof Stmt\Property || $stmt instanceof Stmt\EnumCase ? $i + 1 : $position;
        }
        array_splice($class->stmts, $position, 0, [new Stmt\ClassMethod('__construct', ['flags' => Modifiers::PUBLIC, 'params' => [$param]])]);
    }

    /** Adds a parameter before the ones that have a default value. */
    private function insert(Node\FunctionLike $function, Param $param): void
    {
        if (!$function instanceof Stmt\ClassMethod && !$function instanceof Expr\Closure && !$function instanceof Expr\ArrowFunction && !$function instanceof Stmt\Function_) {
            return;
        }
        $position = 0;
        foreach (array_values($function->params) as $i => $other) {
            $position = null === $other->default && !$other->variadic ? $i + 1 : $position;
        }
        array_splice($function->params, $position, 0, [$param]);
    }

    /** The name of the database that a node has to receive. */
    private function name(Node $node): ?string
    {
        return $this->project->access->used[$node] ?? null;
    }

    private function isRepository(Stmt\Class_ $class): bool
    {
        return $class->extends instanceof Name && Access::isRepositoryClass((string) Access::nameOf($class));
    }

    /** @param array<Node> $stmts */
    private function isRead(array $stmts, Expr\Variable $variable): bool
    {
        return null !== $this->finder->findFirst($stmts, static fn (Node $node) => $node instanceof Expr\Variable && $node->name === $variable->name);
    }

    /** Whether a property is used otherwise than by its assignment. */
    private function isPropertyRead(Stmt\ClassLike $class, string $property): bool
    {
        $assigned = array_map(static fn (Expr\Assign $assign) => $assign->var, $this->finder->findInstanceOf([$class], Expr\Assign::class));

        return null !== $this->finder->findFirst($class->stmts, static fn (Node $node) => $node instanceof Expr && self::isProperty($node, $property) && !\in_array($node, $assigned, true));
    }

    private static function isProperty(Expr $expr, string $property): bool
    {
        return ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) && $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Identifier && $property === $expr->name->toString();
    }

    private static function database(?Node $type): Node\NullableType|Name
    {
        return $type instanceof Node\NullableType ? new Node\NullableType(new Name\FullyQualified(Database::class)) : new Name\FullyQualified(Database::class);
    }
}
