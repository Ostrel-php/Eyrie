<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Converts `persist()`, `remove()` and `flush()`: the entities that Flow found are given to `insert()`, `track()` and
 * `delete()`.
 *
 * @internal
 */
final class Writes
{
    private const array REASONS = [
        'refresh' => 'load the entity again',
        'lock' => 'query the entity with forUpdate() or forShare()',
        'getunitofwork' => 'Eyrie has no unit of work',
        'begintransaction' => 'use transaction(), which commits and rolls back',
        'commit' => 'use transaction(), which commits and rolls back',
        'rollback' => 'use transaction(), which commits and rolls back',
        'getfilters' => 'see filtered() of Eyrie\Database',
        'contains' => 'Eyrie does not keep the entities',
        'geteventmanager' => 'Eyrie has no events',
    ];

    private NodeFinder $finder;
    private Plan $plan;
    private Summary $summary;
    private string $method = '';
    /** @var array<string, true> the variables of the function */
    private array $variables = [];
    /** @var array<string, Event> the flush() that inserts or updates an entity as a whole, by path */
    private array $saved = [];
    /** @var array<int, true> the statements that change only the links */
    private array $linked = [];
    /** @var array<string, bool>|null what the project adds to the relations, by entity and property: whether it is always new */
    private ?array $added = null;
    /** @var array<string, array<int, true>> the parameters that the callers change before a flush() of the method */
    private array $changedBefore = [];

    public function __construct(private readonly Project $project, private readonly Flow $flow)
    {
        $this->finder = new NodeFinder();
        foreach ($flow->summaries as $summary) {
            $this->readCalls($summary);
        }
    }

    /** Looks for the entities that are changed, then given to a method that only calls flush(). */
    private function readCalls(Summary $summary): void
    {
        foreach ($summary->calls as [$method, $arguments, $flush]) {
            if (null === $flush) {
                continue;
            }
            foreach ($arguments as $i => $argument) {
                foreach ($summary->of(Act::Write) as $write) {
                    if ($write->via !== $method && null !== $write->path && $write->stmt->getEndFilePos() < $flush->stmt->getStartFilePos() && \in_array($write->path->key(), array_map(static fn (Path $path) => $path->key(), $argument->paths), true)) {
                        $this->changedBefore[$method][$i] = true;
                    }
                }
            }
        }
    }

    public function plan(string $method): Plan
    {
        $this->plan = new Plan();
        $this->method = $method;
        $this->summary = $this->flow->summaries[$method];
        $function = $this->project->methods[$method];
        $calls = $this->calls($function);
        $flushes = $this->flushes($calls);
        if ([] === $calls && [] === $flushes) {
            return $this->plan;
        }
        $this->variables = $this->saved = [];
        foreach ($this->finder->findInstanceOf([$function], Expr\Variable::class) as $variable) {
            $this->variables[\is_string($variable->name) ? $variable->name : ''] = true;
        }
        try {
            $this->convert($calls, $flushes);
        } catch (NotConvertible $e) {
            $this->plan = new Plan();
            $last = array_last($calls['flush'] ?? array_merge(...array_values($calls)));
            if (null !== $last) {
                $this->plan->failures[] = [$this->statement($last), $e->getMessage()];
            }
        }
        foreach (self::REASONS as $name => $reason) {
            foreach ($calls[$name] ?? [] as $call) {
                $this->plan->failures[] = [$this->statement($call), ($call->name instanceof Identifier ? $call->name->toString() : $name)."(): $reason"];
            }
        }

        return $this->plan;
    }

    /** @return array<string, list<Expr\MethodCall>> the calls of the managers, by method in lower case */
    private function calls(Stmt\ClassMethod|Stmt\Function_ $function): array
    {
        $calls = [];
        foreach ($this->finder->findInstanceOf($function->stmts ?? [], Expr\MethodCall::class) as $call) {
            $name = $call->name instanceof Identifier ? strtolower($call->name->toString()) : '';
            if ((isset(self::REASONS[$name]) || \in_array($name, ['persist', 'remove', 'flush', 'clear', 'detach', 'getreference', 'wrapintransaction', 'transactional'], true)) && $this->project->access->isManager($call->var)) {
                $calls[$name][] = $call;
            }
        }

        return $calls;
    }

    /**
     * The flushes of the function, and the calls of methods that do one after changes that they do not see.
     *
     * @param array<string, list<Expr\MethodCall>> $calls
     *
     * @return list<Event>
     */
    private function flushes(array $calls): array
    {
        $flushes = $this->summary->of(Act::Flush);
        $own = array_merge($calls['flush'] ?? [], $calls['wrapintransaction'] ?? [], $calls['transactional'] ?? []);
        $flushes = array_values(array_filter($flushes, static fn (Event $flush) => null !== $flush->via || \in_array($flush->expr, $own, true)));
        usort($flushes, static fn (Event $a, Event $b) => $a->expr->getEndFilePos() <=> $b->expr->getEndFilePos());

        return $flushes;
    }

    private function statement(Expr $expr): Stmt
    {
        return Access::around($expr, Stmt::class) ?? throw new \LogicException('An expression is in a statement');
    }

    /**
     * @param array<string, list<Expr\MethodCall>> $calls
     * @param list<Event>                          $flushes
     */
    private function convert(array $calls, array $flushes): void
    {
        /** @var \SplObjectStorage<Event, Write> $writes */
        $writes = new \SplObjectStorage();
        foreach ($flushes as $flush) {
            $writes[$flush] = new Write();
        }
        foreach ([[Act::Persist, 'persist'], [Act::Remove, 'remove']] as [$act, $name]) {
            foreach ($calls[$name] ?? [] as $call) {
                $this->given($call, $act, $flushes, $writes);
            }
        }
        $this->linked = [];
        $this->changedLinks($flushes, $writes);
        $this->cascades($flushes, $writes);
        $this->track($flushes, $writes);

        foreach ($flushes as $flush) {
            $this->write($flush, $writes[$flush], \count($flushes));
        }
        foreach ([...$calls['clear'] ?? [], ...$calls['detach'] ?? []] as $call) {
            $stmt = $this->statement($call);
            if ($stmt instanceof Stmt\Expression && $stmt->expr === $call) {
                $this->replace($stmt, []);
            } else {
                $this->plan->failures[] = [$stmt, 'Eyrie keeps no entity: there is nothing to '.($call->name instanceof Identifier ? $call->name->toLowerString() : 'clear')];
            }
        }
        foreach ($calls['getreference'] ?? [] as $call) {
            $this->plan->replaced[$call] = new Expr\MethodCall($this->database($call), 'reference', $call->args);
            $this->plan->changes[] = [[$this->statement($call)], []];
        }
        foreach ([...$calls['wrapintransaction'] ?? [], ...$calls['transactional'] ?? []] as $call) {
            $this->checkTransaction($call);
            $this->plan->replaced[$call] = new Expr\MethodCall($this->database($call), 'transaction', $call->args);
            $this->plan->changes[] = [[$this->statement($call)], []];
        }
    }

    /** The closure of a transaction receives the database: nothing can still need its entity manager. */
    private function checkTransaction(Expr\MethodCall $call): void
    {
        $closure = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
        $param = $closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction ? $closure->params[0] ?? null : throw new NotConvertible('the closure of the transaction receives the database of Eyrie');
        if (null === $param || !$param->var instanceof Expr\Variable) {
            return;
        }
        $name = $param->var->name;
        $queries = $this->project->plan($this->method);
        $reads = $this->finder->find($closure instanceof Expr\Closure ? $closure->stmts : [$closure->expr], static fn (Node $node) => $node instanceof Expr\Variable && $node->name === $name);
        foreach ($reads as $read) {
            for ($node = $read; $node !== $closure && $node instanceof Node && !isset($this->plan->replaced[$node]) && !isset($queries->replaced[$node]); $node = $node->getAttribute('parent')) {
            }
            if ($node === $closure) {
                throw new NotConvertible('the transaction still needs the entity manager');
            }
        }
        if ([] === $reads && !isset($this->project->access->holders[$param])) {
            $closure->params = [];
        }
    }

    private function database(Expr\MethodCall $call): Expr
    {
        $database = $this->project->access->database($call->var);
        $holder = $this->project->access->found();
        if (null !== $holder) {
            $this->plan->holders[] = $holder;
        }

        return Context::copy($database);
    }

    /** @param list<Stmt> $by */
    private function replace(Stmt $stmt, array $by, string ...$notes): void
    {
        $this->plan->replaced[$stmt] = $by;
        $this->plan->changes[] = [[$stmt], array_values($notes)];
    }

    // persist() and remove()

    /**
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function given(Expr\MethodCall $call, Act $act, array $flushes, \SplObjectStorage $writes): void
    {
        $stmt = $this->statement($call);
        $entity = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : throw new NotConvertible('persist() without an entity');
        if (!$stmt instanceof Stmt\Expression || $stmt->expr !== $call) {
            throw new NotConvertible('persist() or remove() is a part of an expression');
        }
        $paths = array_values(array_filter(array_map(static fn (Event $event) => $event->expr === $call ? $event->path : null, $this->summary->of($act))));
        if ([] === $paths) {
            throw new NotConvertible('the class of the entity given to '.(Act::Persist === $act ? 'persist' : 'remove').'() is not found');
        }
        $isNew = Act::Persist === $act ? $this->isNew($paths) : false;
        $extra = $this->related($entity, $paths, $act);
        $after = $this->after($stmt, $flushes);
        if ([] === $after || $this->isSometimes($after)) {
            // written by the flush() of another method, or by none
            $database = $this->database($call);
            $new = Act::Remove === $act ? [self::call($database, 'delete', [$entity, ...$extra])] : $this->saved($database, $entity, $extra, [], $isNew, $paths);
            $this->replace($stmt, $new, [] === $after ? 'written here, and no longer by the flush() of another method' : 'written here, whatever the parameter that asked for a flush()');

            return;
        }
        $list = match (true) {
            Act::Remove === $act => 'deleted',
            null === $isNew => 'saved',
            $isNew => 'inserted',
            default => 'updated',
        };
        if (false === $isNew && Act::Persist === $act && !array_any($paths, static fn (Path $path) => Origin::Parameter === $path->root->origin)) {
            $this->replace($stmt, []); // an entity that Doctrine loaded: persist() does nothing

            return;
        }
        $place = Place::of($stmt);
        $isDirect = 1 === \count($after) && null !== Place::of($after[0]->stmt)->in($place->block()) && !$this->isChangedBetween($entity, $stmt, $after[0]->stmt);
        $links = Act::Persist === $act && false !== $isNew ? $this->links($entity, $paths) : [];
        if ($isDirect) {
            $this->replace($stmt, []);
            $write = $writes[$after[0]];
            if ('saved' === $list && $entity instanceof Expr\Variable && \is_string($entity->name)) {
                $write->related[$entity->name] = $extra;
                $extra = [];
                array_walk($paths, fn (Path $path) => $this->saved[$path->key()] = $after[0]);
            }
            $write->add($list, array_map(static fn (Expr $expr) => new Arg(Context::copy($expr), unpack: $expr->hasAttribute(self::UNPACK)), [$entity, ...'updated' === $list ? [] : $extra]));
            array_push($write->links, ...$links);
            if ('saved' === $list || 'updated' === $list) {
                $write->notes[$this->whole($paths)] = true;
            }

            return;
        }
        $class = $this->flow->classOf($paths[0]);
        // the links of the entities are written after them: they have a list of their own
        $name = [] === $links || null === $class ? $list : $list.new \ReflectionClass($class)->getShortName().'s';
        $this->replace($stmt, $this->collected($list, $stmt, $entity, $extra, $after, $writes, $name));
        foreach ([] === $links ? [] : $after as $flush) {
            foreach ($links as [, $class, $property]) {
                $writes[$flush]->lists[$name][$property] = $class;
            }
        }
    }

    /**
     * The entities of a loop or of a condition, put in a list that the flush() writes.
     *
     * @param list<Expr>                      $extra
     * @param list<Event>                     $after
     * @param \SplObjectStorage<Event, Write> $writes
     *
     * @return list<Stmt>
     */
    private function collected(string $list, Stmt $stmt, Expr $entity, array $extra, array $after, \SplObjectStorage $writes, ?string $name = null, ?string $parent = null): array
    {
        $variable = $this->variable($name ?? $list);
        $this->startBefore($variable, new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]), Place::of($stmt), ...array_map(static fn (Event $flush) => Place::of($flush->stmt), $after));
        $added = [new Stmt\Expression(new Expr\Assign(new Expr\ArrayDimFetch(new Expr\Variable($variable)), $entity))];
        if ([] !== $extra && null !== $name && $name !== $list) {
            // the entities of another class are not in the list whose links are written
            $other = $this->variable($list);
            $this->startBefore($other, new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]), Place::of($stmt), ...array_map(static fn (Event $flush) => Place::of($flush->stmt), $after));
        }
        foreach ($extra as $expr) {
            $added[] = $expr->hasAttribute(self::UNPACK)
                ? new Stmt\Expression(new Expr\FuncCall(new Name('array_push'), [new Arg(new Expr\Variable($other ?? $variable)), new Arg(Context::copy($expr), unpack: true)]))
                : new Stmt\Expression(new Expr\Assign(new Expr\ArrayDimFetch(new Expr\Variable($other ?? $variable)), Context::copy($expr)));
        }
        foreach ($after as $flush) {
            foreach (isset($other) ? [$variable, $other] : [$variable] as $written) {
                $writes[$flush]->add($list, [new Arg(new Expr\Variable($written), unpack: true)], $parent);
            }
            if ($flush !== array_last($after) || null !== Place::of($flush->stmt)->loop()) {
                $writes[$flush]->reset += array_fill_keys(isset($other) ? [$variable, $other] : [$variable], true);
            }
        }

        return $added;
    }

    private const string UNPACK = 'eyrie_unpack';

    /**
     * Whether the entities are new, null when they are not all the same.
     *
     * @param list<Path> $paths
     */
    private function isNew(array $paths): ?bool
    {
        $origins = [];
        foreach ($paths as $path) {
            foreach ($this->flow->origins($path) as $origin) {
                $origins[Origin::Created === $origin->root->origin && [] === array_diff($origin->steps, [Path::ITEM]) ? 'new' : (\in_array($origin->root->origin, [Origin::Parameter, Origin::Unknown, Origin::This], true) && [] === $origin->steps ? 'unknown' : 'loaded')] = true;
            }
        }

        return match (true) {
            isset($origins['unknown']) || 1 !== \count($origins) => null,
            default => isset($origins['new']),
        };
    }

    /**
     * The statements that insert an entity, or update it when it is not a new one.
     *
     * @param list<Expr> $extra what is inserted with a new entity
     * @param list<Arg>  $added what is inserted when the entity exists
     * @param list<Path> $paths
     *
     * @return list<Stmt>
     */
    private function saved(Expr $database, Expr $entity, array $extra, array $added, ?bool $isNew, array $paths): array
    {
        if (null !== $isNew) {
            return [$isNew ? self::call($database, 'insert', [$entity, ...$extra]) : self::call($database, 'update', [$entity])];
        }
        $known = [self::call($database, 'update', [$entity]), ...[] === $added ? [] : [self::called($database, 'insert', $added)]];

        return [new Stmt\If_($this->hasKey($entity, $paths), ['stmts' => $known, 'else' => new Stmt\Else_([self::call(Context::copy($database), 'insert', [$entity, ...$extra])])])];
    }

    /**
     * `isset($article->id)`: the primary key that the database gives.
     *
     * @param list<Path> $paths
     */
    private function hasKey(Expr $entity, array $paths): Expr
    {
        $class = $this->flow->classOf($paths[0]) ?? throw new NotConvertible('the class of the entity is not found');
        $metadata = $this->project->doctrine->getClassMetadata($class);
        if (!$metadata->usesIdGenerator() || 1 !== \count($metadata->getIdentifierFieldNames()) || !$entity instanceof Expr\Variable) {
            throw new NotConvertible('persist() receives new entities and loaded ones: call insert() or update()');
        }

        return new Expr\Isset_([new Expr\PropertyFetch(Context::copy($entity), $metadata->getIdentifierFieldNames()[0])]);
    }

    /** @param list<Path> $paths */
    private function whole(array $paths): string
    {
        return null === $this->isNew($paths) ? 'the entity is new or not: insert() when it has no primary key' : 'update() writes every column: track() the entity before the code that changes it to write only its changes';
    }

    /**
     * The flushes that can write what a statement asks for: the next ones, until one that always runs after it.
     *
     * @param list<Event> $flushes
     *
     * @return list<Event>
     */
    private function after(Stmt $stmt, array $flushes): array
    {
        $place = Place::of($stmt);
        $loop = $place->loop();
        $after = [];
        foreach ($flushes as $flush) {
            if ($flush->expr->getEndFilePos() < $stmt->getEndFilePos()) {
                continue;
            }
            $other = Place::of($flush->stmt);
            $shared = $this->isTransaction($flush) ? ($this->isInside($stmt, $flush->expr) ? $place->levels[0][0] : null) : Place::shared($place, $other);
            if (null === $shared) {
                continue;
            }
            $after[] = $flush;
            if ($this->isTransaction($flush) || $other->block() === $shared) {
                return $after;
            }
        }
        foreach (null === $loop ? [] : $flushes as $flush) {
            if ($flush->expr->getEndFilePos() < $stmt->getEndFilePos() && null !== $loop && $this->isInside($flush->stmt, $loop)) {
                $after[] = $flush;
            }
        }

        return $after;
    }

    private function isTransaction(Event $flush): bool
    {
        return null === $flush->via && $flush->expr instanceof Expr\MethodCall && $flush->expr->name instanceof Identifier && 'flush' !== strtolower($flush->expr->name->toString());
    }

    private function isInside(Node $node, Node $other): bool
    {
        return $node->getStartFilePos() >= $other->getStartFilePos() && $node->getEndFilePos() <= $other->getEndFilePos();
    }

    /**
     * Whether some callers ask for no flush(), with a parameter.
     *
     * @param list<Event> $after
     */
    private function isSometimes(array $after): bool
    {
        if (1 !== \count($after) || null === $after[0]->flag) {
            return false;
        }

        return array_any($this->flow->summaries, fn (Summary $summary) => array_any($summary->calls, fn (array $call) => $call[0] === $this->method && null === $call[2]));
    }

    private function isChangedBetween(Expr $entity, Stmt $from, Stmt $to): bool
    {
        if (!$entity instanceof Expr\Variable) {
            return false;
        }

        return null !== $this->finder->findFirst($this->project->methods[$this->method]->stmts ?? [], static fn (Node $node) => ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $entity->name || $node instanceof Stmt\Foreach_ && $node->valueVar instanceof Expr\Variable && $node->valueVar->name === $entity->name)
            && $node->getStartFilePos() > $from->getEndFilePos() && $node->getStartFilePos() < $to->getStartFilePos());
    }

    /**
     * The entities that Doctrine writes with another one: `cascade: ['persist']` and `cascade: ['remove']`.
     *
     * @param list<Path> $paths
     *
     * @return list<Expr>
     */
    private function related(Expr $entity, array $paths, Act $act): array
    {
        $class = $this->flow->classOf($paths[0]);
        $metadata = null === $class ? null : $this->project->doctrine->getClassMetadata($class);
        $related = [];
        foreach ($metadata->associationMappings ?? [] as $name => $mapping) {
            if (Act::Remove === $act ? !$mapping->isCascadeRemove() || $this->project->isDeletedByDatabase($mapping) : !$mapping->isCascadePersist() || !array_any($paths, fn (Path $path) => $this->isAdded($path, $name))) {
                continue;
            }
            if (!$entity instanceof Expr\Variable && !$entity instanceof Expr\PropertyFetch) {
                throw new NotConvertible("the entities of \"$name\" are written too: put the entity in a variable");
            }
            $expr = new Expr\PropertyFetch(Context::copy($entity), $name);
            if (Act::Persist === $act && !array_all($paths, fn (Path $path) => $this->isAddedNew($path, $name))) {
                $expr = $this->unsaved($mapping->isToMany() ? $expr : new Expr\Array_([new ArrayItem($expr)], ['kind' => Expr\Array_::KIND_SHORT]), $mapping->targetEntity);
                $expr->setAttribute(self::UNPACK, true);
            } elseif ($mapping->isToMany()) {
                $expr->setAttribute(self::UNPACK, true);
            }
            $related[] = $expr;
        }

        return $related;
    }

    /**
     * The entities of a list that are not in the database: the ones without a primary key.
     *
     * @param class-string $class
     */
    private function unsaved(Expr $list, string $class): Expr
    {
        $metadata = $this->project->doctrine->getClassMetadata($class);
        if (!$metadata->usesIdGenerator()) {
            throw new NotConvertible('the related entities are inserted too, when they are new: call insert() for them');
        }
        $name = lcfirst($metadata->getReflectionClass()->getShortName());
        $isNew = new Expr\BooleanNot(new Expr\Isset_([new Expr\PropertyFetch(new Expr\Variable($name), $metadata->getSingleIdentifierFieldName())]));

        return new Expr\FuncCall(new Name('array_filter'), [new Arg($list), new Arg(new Expr\ArrowFunction(['static' => true, 'params' => [new Param(new Expr\Variable($name), type: new Name\FullyQualified($class))], 'expr' => $isNew]))]);
    }

    private function isAddedNew(Path $path, string $property): bool
    {
        return array_all($this->flow->origins($path), fn (Path $origin) => ($this->added[$origin->key().':'.$property] ?? true) && !isset($this->added[$origin->key().':'.Path::ANY]));
    }

    /** Whether the project puts new entities in a relation of an entity. */
    private function isAdded(Path $path, string $property): bool
    {
        if (null === $this->added) {
            $this->added = [];
            foreach ($this->flow->summaries as $method => $summary) {
                foreach ($summary->of(Act::Add, Act::Write) as $event) {
                    if (Act::Write === $event->act && Path::ANY !== $event->property && ($event->value?->isEmpty() ?? true)) {
                        continue; // an empty collection
                    }
                    $fields = Path::ANY === $event->property ? $this->project->fields($this->project->methods[$method]) : [];
                    $isNew = Path::ANY !== $event->property && true === $this->isNew([...$event->value->paths ?? [], ...$event->value->items ?? []]);
                    foreach (null === $event->path ? [] : $this->flow->origins($event->path) as $origin) {
                        foreach ([] === $fields ? [$event->property] : $fields as $name) {
                            $this->added[$origin->key().':'.$name] = $isNew && ($this->added[$origin->key().':'.$name] ?? true);
                        }
                    }
                }
            }
        }

        return array_any($this->flow->origins($path), fn (Path $origin) => isset($this->added[$origin->key().':'.$property]) || isset($this->added[$origin->key().':'.Path::ANY]));
    }

    /**
     * The rows of the many-to-many relations of a new entity.
     *
     * @param list<Path> $paths
     *
     * @return list<array{Expr, class-string, string, string|null}>
     */
    private function links(Expr $entity, array $paths): array
    {
        $class = $this->flow->classOf($paths[0]);
        $links = [];
        foreach (null === $class ? [] : $this->manyToMany($class) as $property) {
            if (null !== $class && array_any($paths, fn (Path $path) => $this->isAdded($path, $property))) {
                $links[] = [$entity, $class, $property, null];
            }
        }

        return $links;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function manyToMany(string $class): array
    {
        return array_keys(array_filter($this->project->doctrine->getClassMetadata($class)->associationMappings, static fn (object $mapping) => $mapping instanceof ManyToManyOwningSideMapping));
    }

    /**
     * `$post->getTags()->clear()`: the getter gives a copy of the array, and only the links are written.
     *
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function changedLinks(array $flushes, \SplObjectStorage $writes): void
    {
        foreach ($this->summary->of(Act::Add, Act::Take, Act::Write) as $event) {
            $call = $event->expr;
            $class = null === $event->path ? null : $this->flow->classOf($event->path);
            $isGetter = $call instanceof Expr\MethodCall && $call->name instanceof Identifier && $call->var instanceof Expr\MethodCall && $event->stmt instanceof Stmt\Expression && $event->stmt->expr === $call;
            if (!$isGetter || null === $event->path || null === $class || null !== $event->via || !\in_array($event->property, $this->manyToMany($class), true)) {
                continue;
            }
            $after = $this->after($event->stmt, $flushes);
            $method = ['add' => 'link', 'removeelement' => 'unlink', 'clear' => 'unlink'][$call->name->toLowerString()] ?? null;
            if (null === $method || 1 !== \count($after) || null === Place::of($after[0]->stmt)->in(Place::of($event->stmt)->block())) {
                continue;
            }
            [$entity] = $this->code($event->path);
            $target = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
            $target = null === $target ? new Arg(new Expr\PropertyFetch(Context::copy($entity), $event->property), unpack: true) : new Arg(Context::copy($target));
            $writes[$after[0]]->linked[] = self::called($this->databaseOf($after[0]), $method, [new Arg($entity), new Arg($this->relationOf($class, $event->property)), $target]);
            $writes[$after[0]]->notes['"'.$event->property.'" of the entity still has its previous value'] = true;
            $this->linked[spl_object_id($event->stmt)] = true;
            $this->replace($event->stmt, []);
        }
    }

    /**
     * The new entities added to a collection of a loaded one, and the ones removed from it, with `cascade` and `orphanRemoval`.
     *
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function cascades(array $flushes, \SplObjectStorage $writes): void
    {
        $persisted = array_map(static fn (Event $event) => $event->path?->key(), $this->summary->of(Act::Persist, Act::Remove));
        foreach ($this->summary->of(Act::Write) as $event) {
            if (Path::ANY === $event->property && null !== $event->path && !$this->isStillNew($event->path, $event->stmt, $flushes)) {
                $this->submittedEntities($event, $event->path, $flushes, $writes);
            }
        }
        foreach ($this->summary->of(Act::Add, Act::Take) as $event) {
            $class = null === $event->path ? null : $this->flow->classOf($event->path);
            if (null === $event->path || null === $class || null === $event->value || $this->isStillNew($event->path, $event->stmt, $flushes)) {
                continue;
            }
            $mapping = $this->project->doctrine->getClassMetadata($class)->associationMappings[$event->property ?? ''] ?? null;
            if (null === $mapping || (Act::Add === $event->act ? !$mapping->isCascadePersist() : !$mapping->orphanRemoval)) {
                continue;
            }
            foreach ($event->value->paths as $path) {
                if (\in_array($path->key(), $persisted, true) || (Act::Add === $event->act && true !== $this->isNew([$path]))) {
                    continue;
                }
                $after = $this->after($event->stmt, $flushes);
                $entity = null === $path->root->variable || [] !== $path->steps ? null : new Expr\Variable($path->root->variable);
                if ([] === $after) {
                    continue;
                }
                if (null === $entity) {
                    throw new NotConvertible(Act::Add === $event->act ? "insert() the entities added to \"$event->property\"" : "delete() the entities removed from \"$event->property\"");
                }
                $list = Act::Add === $event->act ? 'inserted' : 'deleted';
                $parent = Act::Add === $event->act ? $this->savedParent($event->path, $after, $writes) : null;
                if (1 === \count($after) && null !== Place::of($after[0]->stmt)->in(Place::of($event->stmt)->block())) {
                    $writes[$after[0]]->add($list, [new Arg($entity)], $parent);
                } else {
                    array_map(fn (Stmt $added) => $this->before($event->stmt, $added), $this->collected($list, $event->stmt, $entity, [], $after, $writes, parent: $parent));
                }
            }
        }
    }

    /**
     * The variable of the entity that receives a new one, when the same flush() writes it whether it is new or not.
     *
     * @param list<Event>                     $after
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function savedParent(Path $path, array $after, \SplObjectStorage $writes): ?string
    {
        if (null !== $this->isNew([$path])) {
            return null;
        }
        $name = [] === $path->steps ? $path->root->variable : null;
        $isSaved = null !== $name && array_all($after, static fn (Event $flush) => isset($writes[$flush]->related[$name]));
        if (!$isSaved && array_any($this->summary->of(Act::Persist), static fn (Event $persist) => $persist->path?->key() === $path->key())) {
            throw new NotConvertible('the entity is new or not: insert() it with the ones added to it, or insert() only these');
        }

        return $isSaved ? $name : null;
    }

    /**
     * The new entities that a form puts in the relations of a loaded one.
     *
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function submittedEntities(Event $event, Path $path, array $flushes, \SplObjectStorage $writes): void
    {
        $class = $this->flow->classOf($path);
        $after = $this->after($event->stmt, $flushes);
        if (null === $class || [] === $after) {
            return;
        }
        $metadata = $this->project->doctrine->getClassMetadata($class);
        foreach ($this->submitted($event, array_values($metadata->getAssociationNames())) as $relation) {
            $mapping = $metadata->getAssociationMapping($relation);
            if ($mapping->isCascadePersist() && $mapping->isToMany()) {
                $list = $this->unsaved(new Expr\PropertyFetch($this->code($path)[0], $relation), $mapping->targetEntity);
                foreach ($after as $flush) {
                    $writes[$flush]->add('inserted', [new Arg(Context::copy($list), unpack: true)], $this->savedParent($path, $after, $writes));
                    if ($mapping->orphanRemoval) {
                        $writes[$flush]->notes["the entities that the form removes from \"$relation\" are not deleted: delete() them"] = true;
                    }
                }
            }
        }
    }

    /**
     * Whether an entity created by the function is not inserted yet.
     *
     * @param list<Event> $flushes
     */
    private function isStillNew(Path $path, Stmt $stmt, array $flushes): bool
    {
        if (true !== $this->isNew([$path])) {
            return false;
        }
        $keys = array_map(static fn (Path $origin) => $origin->key(), $this->flow->origins($path));
        foreach ($this->summary->of(Act::Persist) as $persist) {
            $isSame = null !== $persist->path && [] !== array_intersect($keys, array_map(static fn (Path $origin) => $origin->key(), $this->flow->origins($persist->path)));
            // a method that calls persist() without flush() inserts the entity itself
            if ($isSame && null !== $persist->via && $persist->stmt->getEndFilePos() < $stmt->getStartFilePos()) {
                return false;
            }
            if ($isSame && array_any($this->after($persist->stmt, $flushes), static fn (Event $flush) => $flush->expr->getEndFilePos() < $stmt->getStartFilePos())) {
                return false;
            }
        }

        return true;
    }

    // The changes of the loaded entities

    /**
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function track(array $flushes, \SplObjectStorage $writes): void
    {
        /** @var array<string, array{path: Path, stmts: list<Stmt>, flushes: list<Event>, links: array<string, bool>, isColumn: bool}> $tracked */
        $tracked = [];
        foreach ($this->summary->of(Act::Write, Act::Add, Act::Take) as $event) {
            $path = $event->path;
            $class = null === $path ? null : $this->flow->classOf($path);
            if (null === $path || null === $class || $this->isRemoved($path, $event->stmt) || Origin::This === $path->root->origin || isset($this->linked[spl_object_id($event->stmt)]) || $this->isStillNew($path, $event->stmt, $flushes)) {
                continue;
            }
            $metadata = $this->project->doctrine->getClassMetadata($class);
            $links = $this->linked($metadata, $event);
            $isColumn = Path::ANY === $event->property || $metadata->hasField((string) $event->property) || isset($metadata->embeddedClasses[$event->property ?? ''])
                || ($metadata->hasAssociation((string) $event->property) && $metadata->getAssociationMapping((string) $event->property)->isToOneOwningSide());
            $after = array_values(array_filter($this->after($event->stmt, $flushes), fn (Event $flush) => $flush !== ($this->saved[$path->key()] ?? null) && !$this->isWrittenBy($flush, $path)));
            if (([] === $links && !$isColumn) || [] === $after) {
                continue;
            }
            $key = $path->key();
            $tracked[$key] ??= ['path' => $path, 'stmts' => [], 'flushes' => [], 'links' => [], 'isColumn' => false];
            $tracked[$key]['stmts'][] = $event->stmt;
            array_push($tracked[$key]['flushes'], ...$after);
            foreach ($links as $property) {
                $tracked[$key]['links'][$property] = ($tracked[$key]['links'][$property] ?? false) || Act::Add !== $event->act;
            }
            $tracked[$key]['isColumn'] = $tracked[$key]['isColumn'] || $isColumn;
        }
        $this->changedByCallers($flushes, $writes);
        $columns = array_filter($tracked, static fn (array $one) => $one['isColumn']);
        if ([] !== $columns) {
            $this->startTracking(array_values($columns), $writes);
        }
        foreach ($tracked as $one) {
            foreach ($one['links'] as $property => $isReplaced) {
                $this->relink($one, (string) $property, $isReplaced, $writes);
            }
        }
    }

    /** Whether an entity is always removed when a statement changes it. */
    private function isRemoved(Path $path, Stmt $stmt): bool
    {
        return array_any($this->summary->of(Act::Remove), static fn (Event $remove) => $remove->path?->key() === $path->key() && null !== Place::of($stmt)->in(Place::of($remove->stmt)->block()));
    }

    /**
     * The many-to-many relations that an event changes.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private function linked(ClassMetadata $metadata, Event $event): array
    {
        $all = $this->manyToMany($metadata->getName());

        return Path::ANY === $event->property ? $this->submitted($event, $all) : array_values(array_intersect($all, [$event->property]));
    }

    /**
     * The relations that a form has a field for.
     *
     * @param list<string> $relations
     *
     * @return list<string>
     */
    private function submitted(Event $event, array $relations): array
    {
        return [] === $relations ? [] : array_values(array_intersect($relations, $this->project->fields($this->project->methods[$this->method])));
    }

    /** Whether a method that does the flush() receives the entity, and writes it. */
    private function isWrittenBy(Event $flush, Path $path): bool
    {
        if (null === $flush->via) {
            return false;
        }

        return array_any($this->summary->calls, static fn (array $call) => $call[2] === $flush && array_any($call[1], static fn (Value $value) => array_any($value->paths, static fn (Path $given) => $given->key() === $path->key())));
    }

    /**
     * A parameter that the callers changed: they cannot track it for this flush().
     *
     * @param list<Event>                     $flushes
     * @param \SplObjectStorage<Event, Write> $writes
     */
    private function changedByCallers(array $flushes, \SplObjectStorage $writes): void
    {
        $persisted = [];
        foreach ($this->summary->of(Act::Persist, Act::Remove) as $event) {
            $persisted[$event->path?->root->position ?? -1] = true;
        }
        $params = array_values($this->project->methods[$this->method]->params);
        $own = array_values(array_filter($flushes, static fn (Event $flush) => null === $flush->via));
        foreach (array_keys($this->changedBefore[$this->method] ?? []) as $i) {
            $variable = $params[$i]->var;
            if (!isset($persisted[$i]) && [] !== $own && $variable instanceof Expr\Variable) {
                foreach ($own as $flush) {
                    $writes[$flush]->add('updated', [new Arg(new Expr\Variable($variable->name))]);
                    $writes[$flush]->notes['update() writes every column: track() the entity before the code that changes it to write only its changes'] = true;
                    if (Place::of($flush->stmt)->block() === $this->project->methods[$this->method]) {
                        break; // the next ones have nothing left to write
                    }
                }
            }
        }
    }

    /**
     * @param non-empty-list<array{path: Path, stmts: list<Stmt>, flushes: list<Event>, links: array<string, bool>, isColumn: bool}> $tracked
     * @param \SplObjectStorage<Event, Write>                                                                                        $writes
     */
    private function startTracking(array $tracked, \SplObjectStorage $writes): void
    {
        $starts = [];
        $places = [];
        foreach ($tracked as $one) {
            $starts[] = [$argument, $stmt] = $this->firstChange($one['path'], $one['stmts'], $one['flushes']);
            $places[] = Place::of($stmt);
            foreach ($one['flushes'] as $flush) {
                $places[] = $this->isTransaction($flush) ? Place::of($stmt) : Place::of($flush->stmt);
                $writes[$flush]->isTracked = true;
            }
        }
        $block = Place::shared(...$places) ?? throw new NotConvertible('the entities are changed outside of the closure that writes them');
        usort($starts, static fn (array $a, array $b) => $a[1]->getStartFilePos() <=> $b[1]->getStartFilePos());
        $name = $this->variable('changes');
        $variable = new Expr\Variable($name);
        foreach ($tracked as $one) {
            foreach ($one['flushes'] as $flush) {
                $writes[$flush]->tracker = $name;
            }
        }
        $database = $this->databaseOf(array_merge(...array_column($tracked, 'flushes'))[0]);
        $first = Place::of($starts[0][1])->in($block) ?? $starts[0][1];
        $given = [];
        foreach ($starts as $i => [$argument, $stmt]) {
            if (Place::of($stmt)->block() === $block && $this->isKnownAt($argument, $first)) {
                $given[] = $argument;
                unset($starts[$i]);
            }
        }
        $this->before($first, new Stmt\Expression(new Expr\Assign($variable, new Expr\MethodCall($database, 'track', $given))));
        foreach ($starts as [$argument, $stmt]) {
            $this->before($stmt, new Stmt\Expression(new Expr\MethodCall(new Expr\Variable($name), 'track', [$argument])));
        }
    }

    /**
     * What track() receives, and the statement that it comes before.
     *
     * @param list<Stmt>  $stmts   the ones that change the entity
     * @param list<Event> $flushes
     *
     * @return array{Arg, Stmt}
     */
    private function firstChange(Path $path, array $stmts, array $flushes): array
    {
        $root = $path->root;
        $loop = $root->stmt;
        // the elements of a list, when the changes of the loop are written after it
        if ([] === $path->steps && $loop instanceof Stmt\Foreach_ && $loop->expr instanceof Expr\Variable && $loop->valueVar instanceof Expr\Variable && $loop->valueVar->name === $root->variable
            && !array_any($flushes, fn (Event $flush) => $this->isInside($flush->stmt, $loop))) {
            return [new Arg(new Expr\Variable($loop->expr->name), unpack: true), $loop];
        }
        [$expr, $isList] = $this->code($path);
        $places = array_map(Place::of(...), $stmts);
        $block = Place::shared(...$places) ?? throw new NotConvertible('the entity is changed inside of a closure');
        $known = null === $root->stmt ? null : ($root->stmt instanceof Stmt\Foreach_ ? $root->stmt : Place::of($root->stmt)->block());
        foreach ($places as $place) {
            if (null !== $known && null === $place->in($known)) {
                throw new NotConvertible('the entity is changed where its variable is not known');
            }
        }
        usort($places, static fn (Place $a, Place $b) => $a->levels[\count($a->levels) - 1][1]->getStartFilePos() <=> $b->levels[\count($b->levels) - 1][1]->getStartFilePos());

        return [new Arg($expr, unpack: $isList), $places[0]->in($block) ?? $stmts[0]];
    }

    /** Whether the variables of an argument have their value before a statement. */
    private function isKnownAt(Arg $argument, Stmt $stmt): bool
    {
        $variable = $this->finder->findFirstInstanceOf([$argument], Expr\Variable::class);
        if (null === $variable) {
            return true;
        }

        return !array_any($this->finder->findInstanceOf($this->project->methods[$this->method]->stmts ?? [], Expr\Assign::class), static fn (Expr\Assign $assign) => $assign->var instanceof Expr\Variable && $assign->var->name === $variable->name && $assign->getStartFilePos() >= $stmt->getStartFilePos());
    }

    /**
     * The code that reads a path, and whether it is a list.
     *
     * @return array{Expr, bool}
     */
    private function code(Path $path): array
    {
        $isList = Path::ITEM === array_last($path->steps);
        $steps = $isList ? \array_slice($path->steps, 0, -1) : $path->steps;
        if (null === $path->root->variable || \in_array(Path::ITEM, $steps, true) || $path->root->function !== $this->method) {
            throw new NotConvertible('the entity that changes has no variable here: load it in a variable, then track() it');
        }
        $code = new Expr\Variable($path->root->variable);
        foreach ($steps as $step) {
            $code = new Expr\PropertyFetch($code, $step);
        }

        return [$code, $isList];
    }

    /**
     * @param array{path: Path, stmts: list<Stmt>, flushes: list<Event>, links: array<string, bool>, isColumn: bool} $one
     * @param \SplObjectStorage<Event, Write>                                                                        $writes
     */
    private function relink(array $one, string $property, bool $isReplaced, \SplObjectStorage $writes): void
    {
        [$code, $isList] = $this->code($one['path']);
        $class = $this->flow->classOf($one['path']) ?? throw new NotConvertible('the class of the entity is not found');
        if ($isList || 1 !== \count(array_unique($one['flushes'], \SORT_REGULAR))) {
            throw new NotConvertible("the entities of \"$property\" change: see link() and unlink()");
        }
        $previous = null;
        if ($isReplaced) {
            [, $stmt] = $this->firstChange($one['path'], $one['stmts'], $one['flushes']);
            $previous = $this->variable(isset($this->variables[$property]) ? 'previous'.ucfirst($property) : $property);
            $this->before($stmt, new Stmt\Expression(new Expr\Assign(new Expr\Variable($previous), new Expr\PropertyFetch(Context::copy($code), $property))));
        }
        $writes[$one['flushes'][0]]->links[] = [$code, $class, $property, $previous];
    }

    private function variable(string $name): string
    {
        return isset($this->variables[$name]) ? $this->variable('all'.ucfirst($name)) : $name;
    }

    /** Gives a value to a variable before the first of several places. */
    private function startBefore(string $variable, Expr $value, Place ...$places): void
    {
        $block = Place::shared(...$places) ?? throw new NotConvertible('the entities are written by a closure');
        $first = array_reduce($places, static function (?Stmt $first, Place $place) use ($block): ?Stmt {
            $stmt = $place->in($block);

            return null === $first || (null !== $stmt && $stmt->getStartFilePos() < $first->getStartFilePos()) ? $stmt : $first;
        });
        $key = $variable.':'.spl_object_id($first ?? $block);
        if (null !== $first && !isset($this->plan->started[$key])) {
            $this->plan->started[$key] = true;
            $this->before($first, new Stmt\Expression(new Expr\Assign(new Expr\Variable($variable), $value)));
        }
    }

    private function before(Stmt $stmt, Stmt $new): void
    {
        $this->plan->before[$stmt] = [...$this->plan->before[$stmt] ?? [], $new];
    }

    // flush()

    private function databaseOf(Event $flush): Expr
    {
        $closure = $this->isTransaction($flush) && $flush->expr instanceof Expr\MethodCall && ($flush->expr->args[0] ?? null) instanceof Arg ? $flush->expr->args[0]->value : null;
        $param = $closure instanceof Expr\Closure ? $closure->params[0] ?? null : null;
        if (null === $param && null === $flush->via && $flush->expr instanceof Expr\MethodCall) {
            return $this->database($flush->expr);
        }
        $database = $closure instanceof Expr\Closure && null !== $param ? $this->project->access->databaseOf($param, $closure) : $this->project->access->databaseAt($flush->stmt);
        $holder = $this->project->access->found();
        if (null !== $holder) {
            $this->plan->holders[] = $holder;
        }

        return Context::copy($database);
    }

    private function write(Event $flush, Write $write, int $count): void
    {
        $isTransaction = $this->isTransaction($flush);
        if ($write->isEmpty()) {
            if ($isTransaction && !array_any($this->summary->of(Act::Flush), fn (Event $other) => $other !== $flush && $this->isInside($other->stmt, $flush->expr))) {
                $this->plan->changes[] = [[$flush->stmt], ['no change was found for the flush() at the end of this transaction: check that nothing changes the entities']];
            }
            if (null !== $flush->via || $isTransaction) {
                return;
            }
            if ($this->isSometimes([$flush]) || 1 < $count || [] !== $this->plan->changes) {
                $parent = $flush->stmt->getAttribute('parent');
                $isWhole = $parent instanceof Stmt\If_ && [$flush->stmt] === $parent->stmts && [] === $parent->elseifs && null === $parent->else && $parent->cond instanceof Expr\Variable;
                $this->replace($isWhole ? $parent : $flush->stmt, [], ...$this->isSometimes([$flush]) || $this->isElsewhere($flush) ? [] : ['this flush() is removed, because no change was found for it: check that nothing else changes the entities']);

                return;
            }
            throw new NotConvertible('no change was found for this flush()');
        }
        $stmts = $this->statements($flush, $write, $isTransaction);
        if (null !== $flush->via) {
            foreach ($stmts as $stmt) {
                $this->before($flush->stmt, $stmt);
            }

            return;
        }
        if ($isTransaction) {
            $this->endOfTransaction($flush, $stmts);

            return;
        }
        if (!$flush->stmt instanceof Stmt\Expression || $flush->stmt->expr !== $flush->expr) {
            throw new NotConvertible('flush() is a part of an expression');
        }
        $this->replace($flush->stmt, $stmts, ...array_keys($write->notes));
    }

    /** Whether a flush() writes what another method gave to persist() or to remove(), and now writes itself. */
    private function isElsewhere(Event $flush): bool
    {
        return array_any($this->summary->of(Act::Persist, Act::Remove), fn (Event $event) => null !== $event->via && \in_array($flush, $this->after($event->stmt, [$flush]), true));
    }

    /** @return list<Stmt> */
    private function statements(Event $flush, Write $write, bool $isTransaction): array
    {
        $database = $this->databaseOf($flush);
        $stmts = [];
        if ([] !== $write->args('saved')) {
            foreach ($write->args('saved') as $argument) {
                $paths = array_values(array_filter(array_map(static fn (Event $event) => $event->path, $this->summary->of(Act::Persist)), static fn (?Path $path) => $argument->value instanceof Expr\Variable && $path?->root->variable === $argument->value->name));
                if ($argument->unpack || [] === $paths) {
                    throw new NotConvertible('persist() receives new entities and loaded ones: call insert() or update()');
                }
                array_push($stmts, ...$this->saved($database, $argument->value, $argument->value instanceof Expr\Variable && \is_string($argument->value->name) ? $write->related[$argument->value->name] ?? [] : [], $argument->value instanceof Expr\Variable && \is_string($argument->value->name) ? $write->added[$argument->value->name] ?? [] : [], null, $paths));
            }
        }
        if ([] !== $write->args('inserted')) {
            $stmts[] = self::called($database, 'insert', $write->args('inserted'));
        }
        if ($write->isTracked) {
            $stmts[] = new Stmt\Expression(new Expr\MethodCall(new Expr\Variable((string) $write->tracker), 'save'));
        }
        if ([] !== $write->args('updated')) {
            $stmts[] = self::called($database, 'update', $write->args('updated'));
        }
        foreach ($write->lists as $name => $relations) {
            $entity = new Expr\Variable(isset($this->variables['entity']) ? 'insertedEntity' : 'entity');
            $links = array_merge(...array_map(fn (string $class, string $property) => $this->linking($database, $entity, $class, $property, null), $relations, array_keys($relations)));
            $stmts[] = new Stmt\Foreach_(new Expr\Variable($this->variable($name)), $entity, ['stmts' => $links]);
        }
        foreach ($write->links as [$entity, $class, $property, $previous]) {
            array_push($stmts, ...$this->linking($database, $entity, $class, $property, $previous));
        }
        array_push($stmts, ...$write->linked);
        if ([] !== $write->args('deleted')) {
            $stmts[] = self::called($database, 'delete', $write->args('deleted'));
        }
        $isAlone = $isTransaction || (1 === \count($stmts) && [] === $write->added) || null !== $flush->via || $this->isInTransaction($flush->stmt);
        $stmts = $isAlone ? $stmts : [$this->transaction($database, $stmts)];
        foreach (array_keys($write->reset) as $variable) {
            $stmts[] = new Stmt\Expression(new Expr\Assign(new Expr\Variable($variable), new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT])));
        }

        return $stmts;
    }

    /**
     * @param class-string $class
     *
     * @return list<Stmt>
     */
    private function linking(Expr $database, Expr $entity, string $class, string $property, ?string $previous): array
    {
        $relation = fn () => $this->relationOf($class, $property);
        $stmts = [];
        if (null !== $previous) {
            $stmts[] = self::called($database, 'unlink', [new Arg(Context::copy($entity)), new Arg($relation()), new Arg(new Expr\Variable($previous), unpack: true)]);
        }
        $stmts[] = self::called($database, 'link', [new Arg(Context::copy($entity)), new Arg($relation()), new Arg(new Expr\PropertyFetch(Context::copy($entity), $property), unpack: true)]);

        return $stmts;
    }

    /** @param class-string $class */
    private function relationOf(string $class, string $property): Expr
    {
        $name = strtolower(new \ReflectionClass($class)->getShortName()[0]);

        return new Expr\ArrowFunction(['params' => [new Param(new Expr\Variable($name), type: new Name\FullyQualified($class))], 'expr' => new Expr\PropertyFetch(new Expr\Variable($name), $property)]);
    }

    private function isInTransaction(Stmt $stmt): bool
    {
        for ($closure = Access::around($stmt, Expr\Closure::class); null !== $closure; $closure = Access::around($closure, Expr\Closure::class)) {
            $call = Access::around($closure, Expr\MethodCall::class);
            if (null !== $call && $call->name instanceof Identifier && \in_array(strtolower($call->name->toString()), ['wrapintransaction', 'transactional'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<Stmt> $stmts */
    private function transaction(Expr $database, array $stmts): Stmt
    {
        $uses = [];
        foreach ($this->finder->findInstanceOf($stmts, Expr\Variable::class) as $variable) {
            $arrow = array_any($this->finder->findInstanceOf($stmts, Expr\ArrowFunction::class), static fn (Expr\ArrowFunction $function) => array_any($function->params, static fn (Param $param) => $param->var instanceof Expr\Variable && $param->var->name === $variable->name));
            $isLoop = array_any($stmts, static fn (Stmt $stmt) => $stmt instanceof Stmt\Foreach_ && $stmt->valueVar instanceof Expr\Variable && $stmt->valueVar->name === $variable->name);
            if (\is_string($variable->name) && 'this' !== $variable->name && !$arrow && !$isLoop) {
                $uses[$variable->name] = new Node\ClosureUse(new Expr\Variable($variable->name));
            }
        }

        return new Stmt\Expression(new Expr\MethodCall(Context::copy($database), 'transaction', [new Arg(new Expr\Closure(['uses' => array_values($uses), 'returnType' => new Identifier('void'), 'stmts' => $stmts]))]));
    }

    /**
     * wrapInTransaction() ends by a flush().
     *
     * @param list<Stmt> $stmts
     */
    private function endOfTransaction(Event $flush, array $stmts): void
    {
        $closure = $flush->expr instanceof Expr\MethodCall && ($flush->expr->args[0] ?? null) instanceof Arg ? $flush->expr->args[0]->value : null;
        $last = $closure instanceof Expr\Closure ? array_last($closure->stmts) : null;
        if (!$closure instanceof Expr\Closure || null === $last) {
            throw new NotConvertible('the changes of a transaction without statements');
        }
        $this->checkReturns($closure, $last);
        if ($last instanceof Stmt\Return_) {
            array_walk($stmts, fn (Stmt $stmt) => $this->before($last, $stmt));
        } else {
            $this->plan->after[$last] = $stmts;
        }
    }

    /** Refuses the transactions that end before their last statement, once something has changed. */
    private function checkReturns(Expr\Closure $closure, Stmt $last): void
    {
        $changes = array_filter(array_map(static fn (Event $event) => $event->stmt, $this->summary->of(Act::Write, Act::Add, Act::Take, Act::Persist, Act::Remove)), fn (Stmt $stmt) => $this->isInside($stmt, $closure));
        foreach ($this->finder->findInstanceOf($closure->stmts, Stmt\Return_::class) as $return) {
            $isOwn = Access::around($return, Node\FunctionLike::class) === $closure;
            $loop = Place::of($return)->loop();
            if ($isOwn && array_any($changes, fn (Stmt $stmt) => $stmt === $return || ($return !== $last && ($stmt->getStartFilePos() < $return->getStartFilePos() || (null !== $loop && $this->isInside($stmt, $loop)))))) {
                throw new NotConvertible('the transaction returns before the end of its changes: write them before each return');
            }
        }
    }

    /** @param list<Expr> $arguments */
    private static function call(Expr $database, string $method, array $arguments): Stmt
    {
        return self::called($database, $method, array_map(static fn (Expr $argument) => new Arg(Context::copy($argument), unpack: $argument->hasAttribute(self::UNPACK)), $arguments));
    }

    /** @param list<Arg> $arguments */
    private static function called(Expr $database, string $method, array $arguments): Stmt
    {
        return new Stmt\Expression(new Expr\MethodCall(Context::copy($database), $method, $arguments));
    }
}
