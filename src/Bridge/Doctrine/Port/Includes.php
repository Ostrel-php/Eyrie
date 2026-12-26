<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Eyrie\Bridge\Doctrine\Expressions;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;

/**
 * The relations that Doctrine loads when the code reads them: each one becomes an include() of the query that loads the
 * entity.
 *
 * @internal
 */
final class Includes
{
    /** @var \SplObjectStorage<Expr, array<string, list<string>>> the relations by query, by path */
    public \SplObjectStorage $queries;
    /** @var \SplObjectStorage<Param, array<string, list<string>>> the same for the entities that Symfony gives to an action */
    public \SplObjectStorage $arguments;
    /** What nothing can load. */
    public Plan $plan;

    public function __construct(private readonly Project $project)
    {
        $this->queries = new \SplObjectStorage();
        $this->arguments = new \SplObjectStorage();
        $this->plan = new Plan();
    }

    public function read(Flow $flow): void
    {
        $called = [];
        foreach ($flow->summaries as $summary) {
            foreach ($summary->calls as [$method]) {
                $called[$method] = true;
            }
        }
        foreach ($flow->summaries as $method => $summary) {
            foreach ($summary->events as $event) {
                if (null === $event->path) {
                    continue;
                }
                foreach ($this->relations($flow, $event, $method) as $relation) {
                    foreach ($flow->origins($event->path, false) as $origin) {
                        $this->need($origin, [...array_values(array_diff($origin->steps, [Path::ITEM])), $relation], $event, isset($called[$origin->root->function]));
                    }
                }
            }
        }
    }

    /**
     * The relations that an event reads.
     *
     * @return list<string>
     */
    private function relations(Flow $flow, Event $event, string $method): array
    {
        if (Act::Read === $event->act) {
            return [(string) $event->property];
        }
        $class = null === $event->path ? null : $flow->classOf($event->path);
        $metadata = null === $class ? null : $this->project->doctrine->getClassMetadata($class);
        if (null === $metadata) {
            return [];
        }
        if (Act::Remove === $event->act) {
            return array_keys(array_filter($metadata->associationMappings, fn (object $mapping) => $mapping->isCascadeRemove() && !$this->project->isDeletedByDatabase($mapping)));
        }

        // a form reads the value of its fields
        return Act::Write === $event->act && Path::ANY === $event->property ? array_values(array_intersect($metadata->getAssociationNames(), $this->project->fields($this->project->methods[$method]))) : [];
    }

    /** @param non-empty-list<string> $relations */
    private function need(Path $origin, array $relations, Event $event, bool $isCalled): void
    {
        $root = $origin->root;
        $key = implode('.', $relations);
        if (Origin::Loaded === $root->origin && null !== $root->expr) {
            $isReference = $root->expr instanceof Expr\MethodCall && $root->expr->name instanceof Identifier && 'getreference' === strtolower($root->expr->name->toString());
            if ($isReference) {
                $this->plan->failures[] = [$event->stmt, "\"$key\" is read from an entity of reference(), which only has its primary key: load it"];
            } else {
                $this->queries[$root->expr] = [$key => $relations] + ($this->queries[$root->expr] ?? []);
            }

            return;
        }
        if (Origin::Unknown === $root->origin) {
            $this->plan->failures[] = [$event->stmt, "\"$key\" is read here: include() it in the query that loads the entity"];

            return;
        }
        if (Origin::Parameter !== $root->origin || $isCalled) {
            return; // the code that calls the method reads the relation too
        }
        $method = $this->project->methods[$root->function];
        $param = array_values($method->params)[$root->position ?? 0];
        $isGiven = array_any($param->attrGroups, static fn ($group) => array_any($group->attrs, static fn ($attribute) => 'CurrentUser' === $attribute->name->getLast()));
        if ($method instanceof Stmt\ClassMethod && Access::isAction($method) && !$isGiven && null !== $root->class && [] === array_intersect($origin->steps, [Path::ITEM])) {
            $this->arguments[$param] = [$key => $relations] + ($this->arguments[$param] ?? []);
        } elseif (null !== $root->class) {
            $this->plan->failures[] = [$event->stmt, "\"$key\" is read here: include() it in the query that loads the entity"];
        }
    }

    /**
     * Without the relations that a longer path loads too.
     *
     * @param array<string, list<string>> $paths
     *
     * @return array<string, list<string>>
     */
    public static function longest(array $paths): array
    {
        ksort($paths);

        return array_filter($paths, static fn (string $path) => !array_any(array_keys($paths), static fn (string $other) => str_starts_with($other, $path.'.')), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Adds the relations to the code of a query, before what runs it.
     *
     * @param class-string $entity
     * @param list<string> $known  the paths that the query already loads
     */
    public function add(Expr $load, string $entity, Expr $code, array $known): Expr
    {
        if (!isset($this->queries[$load])) {
            return $code;
        }
        if ($code instanceof Expr\BinaryOp\Coalesce) {
            $code->left = $this->add($load, $entity, $code->left, $known);

            return $code;
        }
        if ($code instanceof Expr\New_ && ($code->args[0] ?? null) instanceof Arg) {
            $code->args[0]->value = $this->add($load, $entity, $code->args[0]->value, $known);

            return $code;
        }
        $isRun = $code instanceof Expr\MethodCall && $code->name instanceof Identifier && \in_array($code->name->toString(), ['toList', 'first'], true);
        $query = $isRun ? $code->var : $code;
        foreach (self::longest($this->queries[$load]) as $key => $relations) {
            if (!array_any($known, static fn (string $path) => $path === $key || str_starts_with($path, $key.'.'))) {
                $query = new Expr\MethodCall($query, 'include', array_map(static fn (Expr $closure) => new Arg($closure), $this->closures($entity, $relations)));
            }
        }
        if ($isRun) {
            $code->var = $query;
        } else {
            $code = $query;
        }

        return Printer::layout($code);
    }

    /**
     * The `include:` argument of the finders of Eyrie\FindsEntities.
     *
     * @param class-string $entity
     */
    public function argument(Expr $load, string $entity): ?Arg
    {
        if (!isset($this->queries[$load])) {
            return null;
        }
        $items = [];
        foreach (self::longest($this->queries[$load]) as $relations) {
            $closures = $this->closures($entity, $relations);
            $items[] = new ArrayItem(1 === \count($closures) ? $closures[0] : self::lines($closures));
        }

        return new Arg(1 === \count($items) && !$items[0]->value instanceof Expr\Array_ ? new Expr\Array_($items, ['kind' => Expr\Array_::KIND_SHORT]) : self::lines(array_column($items, 'value')), name: new Identifier('include'));
    }

    /** @param list<Expr> $values */
    private static function lines(array $values): Expr\Array_
    {
        return new Expr\Array_(array_map(static fn (Expr $value) => new ArrayItem($value), $values), ['kind' => Expr\Array_::KIND_SHORT, Printer::LINE => true]);
    }

    /**
     * @param class-string $entity
     * @param list<string> $relations
     *
     * @return non-empty-list<Expr> a closure for each collection, and one for what follows the last
     */
    private function closures(string $entity, array $relations): array
    {
        $closures = [];
        $path = null;
        $start = $class = $entity;
        foreach ($relations as $relation) {
            if (null === $path) {
                $start = $class;
                $path = new Expr\Variable(self::variable($class));
            }
            $path = new Expr\PropertyFetch($path, $relation);
            $metadata = $this->project->doctrine->getClassMetadata($class);
            $class = $metadata->getAssociationTargetClass($relation);
            if ($metadata->isCollectionValuedAssociation($relation)) {
                $closures[] = $this->closure($start, $path);
                $path = null;
            }
        }
        if (null !== $path) {
            $closures[] = $this->closure($start, $path);
        }

        return $closures ?: throw new \LogicException('A path has a relation');
    }

    /** @param class-string $class */
    private function closure(string $class, Expr $body): Expr
    {
        return Expressions::closure(self::variable($class), $this->project->doctrine->getClassMetadata($class), $body);
    }

    private static function variable(string $class): string
    {
        return strtolower(substr((string) strrchr('\\'.$class, '\\'), 1, 1));
    }
}
