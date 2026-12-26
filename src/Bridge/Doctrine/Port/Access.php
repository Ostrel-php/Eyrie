<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ConnectionRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Eyrie\Bridge\Doctrine\NotConvertible;
use Eyrie\Database;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * How the code reaches Doctrine, and the `Eyrie\Database` that takes its place: a property, an argument, or the repository.
 *
 * @internal
 */
final class Access
{
    /** The methods that lead to a manager or to a repository. */
    private const array STEPS = ['getmanager', 'getmanagerforclass', 'getentitymanager', 'getrepository', 'getdoctrine'];

    /** @var \SplObjectStorage<Param|Stmt\Property, string> what holds Doctrine and is read by the converted code, with the name of its database */
    public \SplObjectStorage $holders;
    /** @var \SplObjectStorage<Stmt\ClassLike|Node\FunctionLike, string> what needs a database and holds no manager */
    public \SplObjectStorage $added;
    /** @var \SplObjectStorage<Node, string> the ones that the converted code really uses */
    public \SplObjectStorage $used;
    /** What the last call of database() found. */
    private ?Node $found = null;
    /** @var array<string, class-string|null> the entities by repository */
    private array $entities = [];

    public function __construct(private readonly Project $project)
    {
        $this->holders = new \SplObjectStorage();
        $this->added = new \SplObjectStorage();
        $this->used = new \SplObjectStorage();
    }

    /** Forgets what the converted code reads. */
    public function reset(): void
    {
        $this->holders = new \SplObjectStorage();
        $this->added = new \SplObjectStorage();
        $this->used = new \SplObjectStorage();
    }

    public function isManager(Expr $expr): bool
    {
        return $this->project->types->is($expr, ObjectManager::class);
    }

    public static function isRepositoryClass(string $class): bool
    {
        return is_a($class, ObjectRepository::class, true) || is_a($class, EntityRepository::class, true);
    }

    public function isRepository(Expr $expr): bool
    {
        return ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && 'getrepository' === strtolower($expr->name->toString()))
            || ($expr instanceof Expr\Variable && 'this' === $expr->name && self::isRepositoryClass((string) $this->classAround($expr)))
            || $this->project->types->is($expr, ObjectRepository::class);
    }

    /** The repository that the project declares and that an expression gives, when it is not read from a manager. */
    public function ownRepository(Expr $expr): ?string
    {
        if ($expr instanceof Expr\MethodCall) {
            return null;
        }
        $classes = $expr instanceof Expr\Variable && 'this' === $expr->name ? [(string) $this->classAround($expr)] : $this->project->types->classes($expr);

        return 1 === \count($classes) && isset($this->project->classes[strtolower($classes[0])]) ? $classes[0] : null;
    }

    /** @return class-string|null the entity of a repository */
    public function repositoryEntity(Expr $expr): ?string
    {
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && 'getrepository' === strtolower($expr->name->toString())) {
            return ($expr->args[0] ?? null) instanceof Arg ? self::className($expr->args[0]->value) : null;
        }
        $classes = $expr instanceof Expr\Variable && 'this' === $expr->name ? [(string) $this->classAround($expr)] : $this->project->types->classes($expr);

        $entity = 1 === \count($classes) && self::isRepositoryClass($classes[0]) ? $this->entityOf($classes[0]) : null;
        $origin = null === $entity ? $this->origin($expr) : null;

        return null === $origin ? $entity : $this->repositoryEntity($origin);
    }

    /** What the code gives to a variable or to a property, when it does it once. */
    private function origin(Expr $expr): ?Expr
    {
        $around = match (true) {
            $expr instanceof Expr\Variable => self::around($expr, Node\FunctionLike::class),
            $expr instanceof Expr\PropertyFetch => self::around($expr, Stmt\ClassLike::class),
            default => null,
        };
        $code = new \PhpParser\PrettyPrinter\Standard();
        $assigns = null === $around ? [] : array_values(array_filter(new NodeFinder()->findInstanceOf([$around], Expr\Assign::class), static fn (Expr\Assign $assign) => $assign->var::class === $expr::class && $code->prettyPrintExpr($assign->var) === $code->prettyPrintExpr($expr)));

        return 1 === \count($assigns) ? $assigns[0]->expr : null;
    }

    private function classAround(Node $node): ?string
    {
        return self::nameOf(self::around($node, Stmt\ClassLike::class));
    }

    public static function nameOf(?Stmt\ClassLike $class): ?string
    {
        $name = $class?->namespacedName;

        return $name instanceof Name ? $name->toString() : null;
    }

    /** @return class-string|null */
    public static function className(Expr $expr): ?string
    {
        if (!$expr instanceof Expr\ClassConstFetch || !$expr->class instanceof Name || !$expr->name instanceof Identifier || 'class' !== $expr->name->toString()) {
            return null;
        }
        $class = Source::name($expr->class);

        return class_exists($class) ? $class : null;
    }

    /** @return class-string|null */
    public function entityOf(string $repository): ?string
    {
        if (\array_key_exists($repository, $this->entities)) {
            return $this->entities[$repository];
        }
        $class = $this->project->classes[strtolower($repository)] ?? null;
        $constructor = $class?->getMethod('__construct');
        foreach (new NodeFinder()->findInstanceOf($constructor->stmts ?? [], Expr\StaticCall::class) as $call) {
            $names = $call->class instanceof Name && 'parent' === $call->class->toString() ? new NodeFinder()->findInstanceOf($call->args, Expr\ClassConstFetch::class) : [];
            foreach ($names as $name) {
                $entity = self::className($name);
                if (null !== $entity && $this->project->isEntity($entity)) {
                    return $this->entities[$repository] = $entity;
                }
            }
        }
        if (null !== $class && 1 === preg_match('/@(?:template-)?extends\s+\S+<\s*\\\\?([\w\\\\]+)\s*>/', (string) $class->getDocComment()?->getText(), $m)) {
            $entity = array_find($this->project->entities(), static fn (string $entity) => $entity === $m[1] || str_ends_with($entity, '\\'.$m[1]));
            if (null !== $entity) {
                return $this->entities[$repository] = $entity;
            }
        }
        foreach ($this->project->entities() as $entity) {
            if ($repository === $this->project->doctrine->getClassMetadata($entity)->customRepositoryClassName) {
                return $this->entities[$repository] = $entity;
            }
        }

        return $this->entities[$repository] = null;
    }

    /**
     * @template T of Node
     *
     * @param class-string<T> $type
     *
     * @return T|null the closest node of a type around another one
     */
    public static function around(Node $node, string $type): ?Node
    {
        for ($parent = $node->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof $type) {
                return $parent;
            }
        }

        return null;
    }

    /** The method of the project that a call runs, as `class::method`: null when it is outside of the project. */
    public function method(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call): ?string
    {
        if (!$call->name instanceof Identifier) {
            return null;
        }
        $classes = match (true) {
            $call instanceof Expr\StaticCall => $call->class instanceof Name ? [\in_array($call->class->toLowerString(), ['self', 'static'], true) ? (string) $this->classAround($call) : Source::name($call->class)] : [],
            $call->var instanceof Expr\Variable && 'this' === $call->var->name => [(string) $this->classAround($call)],
            default => $this->project->types->classes($call->var),
        };

        return 1 === \count($classes) ? $this->declared($classes[0], $call->name->toString()) : null;
    }

    public function declared(string $class, string $method): ?string
    {
        if (!method_exists($class, $method)) {
            return null;
        }
        $reflection = new \ReflectionMethod($class, $method);
        $key = strtolower($reflection->getDeclaringClass()->getName().'::'.$method);

        return isset($this->project->methods[$key]) ? $key : null;
    }

    /**
     * The database that takes the place of a manager or of a repository. The code that is converted has to call use().
     *
     * @throws NotConvertible
     */
    public function database(Expr $receiver): Expr
    {
        $this->found = null;

        return $this->read($receiver);
    }

    /** The database that a closure receives. */
    public function databaseOf(Param $param, Node\FunctionLike $closure): Expr
    {
        $this->holders[$param] ??= $this->freeVariable($closure);
        $this->found = $param;

        return new Expr\Variable($this->holders[$param]);
    }

    /** The database of a method that holds no manager. */
    public function databaseAt(Node $node): Expr
    {
        $this->found = null;

        return $this->argument(self::around($node, Stmt\ClassMethod::class) ?? throw new NotConvertible('a function that receives no database'));
    }

    /** What has to receive the database that database() has just given. */
    public function found(): ?Node
    {
        return $this->found;
    }

    public function use(?Node $holder): void
    {
        $name = $holder instanceof Param || $holder instanceof Stmt\Property ? $this->holders[$holder] ?? null : ($holder instanceof Stmt\ClassLike || $holder instanceof Node\FunctionLike ? $this->added[$holder] ?? null : null);
        if (null !== $holder && null !== $name) {
            $this->used[$holder] = $name;
        }
    }

    /** @throws NotConvertible */
    private function read(Expr $receiver): Expr
    {
        $root = $receiver;
        while ($root instanceof Expr\MethodCall && $root->name instanceof Identifier && \in_array(strtolower($root->name->toString()), self::STEPS, true)) {
            $this->checkManager($root);
            $root = $root->var;
        }
        if ($root instanceof Expr\PropertyFetch && $root->var instanceof Expr\Variable && 'this' === $root->var->name && $root->name instanceof Identifier) {
            $property = $root->name->toString();
            $class = self::around($root, Stmt\ClassLike::class) ?? throw new NotConvertible('a property outside of a class');
            if (self::isRepositoryClass((string) self::nameOf($class))) {
                return $this->ofRepository($class);
            }
            $holder = self::property($class, $property);
            foreach (new NodeFinder()->findInstanceOf([$class], Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Expr\PropertyFetch && $assign->var->var instanceof Expr\Variable && 'this' === $assign->var->var->name && $assign->var->name instanceof Identifier && $property === $assign->var->name->toString()) {
                    array_map($this->checkManager(...), new NodeFinder()->findInstanceOf([$assign->expr], Expr\MethodCall::class));
                }
            }

            return $this->ofClass($class, null !== $holder && $this->isDoctrine($root) ? $holder : null);
        }
        if (!$root instanceof Expr\Variable || !\is_string($root->name)) {
            throw new NotConvertible('the entity manager comes from code that is not followed');
        }
        if ('this' === $root->name) {
            $class = self::around($root, Stmt\ClassLike::class);

            return null !== $class && self::isRepositoryClass((string) self::nameOf($class)) ? $this->ofRepository($class) : throw new NotConvertible('the entity manager comes from a parent class');
        }

        return $this->variable($root, (string) $root->name);
    }

    /** Refuses `$doctrine->getManager('archive')`: the database that the code receives is the default one. */
    private function checkManager(Expr\MethodCall $call): void
    {
        $name = $call->name instanceof Identifier ? $call->name->toLowerString() : '';
        $args = array_values(array_filter($call->args, static fn (Node $arg) => $arg instanceof Arg));
        $manager = match (true) {
            'getmanager' === $name => $args[0] ?? null,
            'getrepository' === $name && !$this->isManager($call->var) => array_find($args, static fn (Arg $arg, int $i) => 'persistentManagerName' === ($arg->name?->toString() ?? (1 === $i ? 'persistentManagerName' : null))),
            default => null,
        };
        $value = $manager?->value;
        if (null !== $value && !($value instanceof Node\Scalar\String_ && 'default' === $value->value) && !($value instanceof Expr\ConstFetch && 'null' === $value->name->toLowerString())) {
            throw new NotConvertible('another entity manager than the default one: give its own Eyrie\Database to the class');
        }
    }

    private function isDoctrine(Expr $expr): bool
    {
        return $this->project->types->is($expr, ObjectManager::class, ConnectionRegistry::class);
    }

    private function ofRepository(Stmt\ClassLike $class): Expr
    {
        $name = (string) self::nameOf($class);
        $constructor = class_exists($name) ? new \ReflectionClass($name)->getConstructor() : null;
        if (null === $class->getMethod('__construct') && isset($this->project->classes[strtolower((string) $constructor?->getDeclaringClass()->getName())])) {
            throw new NotConvertible('the repository has the constructor of its parent class: add one that receives the database');
        }
        $this->added[$class] = 'db';
        $this->found = $class;

        return self::ofThis('db');
    }

    private static function ofThis(string $property): Expr
    {
        return new Expr\PropertyFetch(new Expr\Variable('this'), $property);
    }

    private function ofClass(Stmt\ClassLike $class, Param|Stmt\Property|null $holder): Expr
    {
        if (null !== $known = $this->known($class)) {
            return self::ofThis($known);
        }
        if (null === $holder) {
            if (!$this->canInject($class)) {
                throw new NotConvertible('the class cannot receive the database: its constructor is the one of a class outside of the project');
            }
            $this->added[$class] = self::free($class, 'db');
            $this->found = $class;

            return self::ofThis($this->added[$class]);
        }
        $this->holders[$holder] = self::free($class, 'db');
        $this->found = $holder;

        return self::ofThis($this->holders[$holder]);
    }

    /** The property that already holds the database of a class. */
    private function known(Stmt\ClassLike $class): ?string
    {
        if (isset($this->added[$class])) {
            $this->found = $class;

            return $this->added[$class];
        }
        foreach ($this->holders as $holder) {
            if (self::around($holder, Stmt\ClassLike::class) === $class && ($holder instanceof Stmt\Property || $holder->isPromoted())) {
                $this->found = $holder;

                return $this->holders[$holder];
            }
        }
        foreach (self::properties($class) as $name => $property) {
            if ($property->type instanceof Name && Database::class === Source::name($property->type)) {
                return $name;
            }
        }

        return null;
    }

    private function canInject(Stmt\ClassLike $class): bool
    {
        $name = self::nameOf($class);
        if (!$class instanceof Stmt\Class_ || null === $name || !class_exists($name) || $class->isAbstract()) {
            return false;
        }

        return null !== $class->getMethod('__construct') || null === new \ReflectionClass($name)->getConstructor();
    }

    /** @return array<string, Param|Stmt\Property> */
    public static function properties(Stmt\ClassLike $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $properties[$item->name->toString()] = $property;
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Expr\Variable && \is_string($param->var->name)) {
                $properties[$param->var->name] = $param;
            }
        }

        return $properties;
    }

    private static function property(Stmt\ClassLike $class, string $name): Param|Stmt\Property|null
    {
        return self::properties($class)[$name] ?? null;
    }

    private static function free(Stmt\ClassLike $class, string $name): string
    {
        return isset(self::properties($class)[$name]) ? 'database' : $name;
    }

    /** @throws NotConvertible */
    private function variable(Expr\Variable $variable, string $name): Expr
    {
        for ($node = $variable; null !== $function = self::around($node, Node\FunctionLike::class); $node = $function) {
            foreach ($function->getParams() as $param) {
                if (!$param->var instanceof Expr\Variable || $name !== $param->var->name) {
                    continue;
                }
                if ($param->isPromoted()) {
                    return $this->ofClass(self::around($param, Stmt\ClassLike::class) ?? throw new NotConvertible('a constructor outside of a class'), $param);
                }
                if ($this->isDoctrine($variable)) {
                    if (self::isImposed($function)) {
                        return $this->ofClass(self::around($function, Stmt\ClassLike::class) ?? throw new NotConvertible('a method outside of a class'), null);
                    }
                    $this->checkSignature($function);
                    $this->holders[$param] ??= $this->freeVariable($function);
                    $this->found = $param;

                    return new Expr\Variable($this->holders[$param]);
                }

                return $this->argument($function);
            }
            foreach (new NodeFinder()->findInstanceOf($function->getStmts() ?? [], Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Expr\Variable && $name === $assign->var->name && !($assign->expr instanceof Expr\Variable && $name === $assign->expr->name)) {
                    return $this->read($assign->expr);
                }
            }
        }

        throw new NotConvertible("the entity manager \$$name is not followed");
    }

    /** A repository received as an argument: the database becomes another one. */
    private function argument(Node\FunctionLike $function): Expr
    {
        if (!$function instanceof Stmt\ClassMethod) {
            throw new NotConvertible('the repository is the argument of a closure');
        }
        $class = self::around($function, Stmt\ClassLike::class);
        if (null !== $class && null !== $known = $this->known($class)) {
            return self::ofThis($known);
        }
        if (self::isAction($function)) {
            $this->added[$function] ??= $this->freeVariable($function);
            $this->found = $function;

            return new Expr\Variable($this->added[$function]);
        }

        return $this->ofClass($class ?? throw new NotConvertible('a method outside of a class'), null);
    }

    /** Whether Symfony gives the arguments of a method: the actions of a controller. */
    public static function isAction(Stmt\ClassMethod $method): bool
    {
        $class = self::around($method, Stmt\ClassLike::class);
        $attributes = array_merge(...array_map(static fn (Node\AttributeGroup $group) => $group->attrs, [...$method->attrGroups, ...$class->attrGroups ?? []]));

        return $method->isPublic() && (!$method->isMagic() || '__invoke' === $method->name->toString())
            && (array_any($attributes, static fn (Node\Attribute $attribute) => \in_array($attribute->name->getLast(), ['Route', 'AsController'], true)) || is_a((string) self::nameOf($class), 'Symfony\Bundle\FrameworkBundle\Controller\AbstractController', true));
    }

    /** Whether a parent class or an interface declares a method: its signature cannot change. */
    public static function isImposed(Node\FunctionLike $function): bool
    {
        $class = $function instanceof Stmt\ClassMethod ? self::nameOf(self::around($function, Stmt\ClassLike::class)) : null;
        if (!$function instanceof Stmt\ClassMethod || null === $class || !class_exists($class) || '__construct' === $function->name->toString()) {
            return false;
        }
        $reflection = new \ReflectionClass($class);
        $parents = [...$reflection->getInterfaces(), ...false === $reflection->getParentClass() ? [] : [$reflection->getParentClass()]];

        return array_any($parents, static fn (\ReflectionClass $parent) => $parent->hasMethod($function->name->toString()));
    }

    /** @throws NotConvertible */
    private function checkSignature(Node\FunctionLike $function): void
    {
        if (!$function instanceof Stmt\ClassMethod || '__construct' === $function->name->toString()) {
            return;
        }
        if (!self::isAction($function) && [] === $this->project->calls($function)) {
            throw new NotConvertible('the entity manager is the argument of '.$function->name->toString().'(), whose calls are not found');
        }
    }

    private function freeVariable(Node\FunctionLike $function): string
    {
        return null === new NodeFinder()->findFirst([$function], static fn (Node $node) => $node instanceof Expr\Variable && 'db' === $node->name) ? 'db' : 'database';
    }

    /** The visibility of a new property, as the ones around it. */
    public static function flags(Stmt\ClassLike $class): int
    {
        return Modifiers::PRIVATE | ($class instanceof Stmt\Class_ && $class->isReadonly() ? 0 : Modifiers::READONLY);
    }
}
