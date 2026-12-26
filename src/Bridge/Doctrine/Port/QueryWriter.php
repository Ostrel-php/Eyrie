<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use Eyrie\Bridge\Doctrine\Parameter;
use Eyrie\Bridge\Doctrine\QueryTranslator;
use Eyrie\Results;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Writes the queries of Eyrie that replace the builders read by Queries. A builder that runs once becomes a single query,
 * and one that is changed by conditions of the code, or that runs several times, stays in a variable.
 *
 * @internal
 */
final class QueryWriter
{
    /** What gives the entities of a query, and not their values. */
    private const array ENTITIES = ['getResult', 'getOneOrNullResult', 'getSingleResult', 'toIterable', 'execute', Queries::PAGINATOR, Queries::WINDOW];

    /** @var array<string, true> what the developer has to check in the query being written */
    private array $notes = [];

    public function __construct(private readonly Project $project, private readonly Texts $texts)
    {
    }

    /**
     * @param list<Track>                      $tracks
     * @param list<array{Stmt, string, Track}> $helpers
     */
    public function write(Plan $plan, array $tracks, array $helpers, Stmt\ClassMethod|Stmt\Function_ $function): void
    {
        $this->name($tracks, $function);
        foreach ($tracks as $track) {
            foreach ($track->steps as $step) {
                if (\in_array($step->method, self::ENTITIES, true) && null !== $entity = $this->selected($step->after)) {
                    $plan->loads[$step->expr] = [$entity, !\in_array($step->method, ['getOneOrNullResult', 'getSingleResult'], true)];
                }
            }
        }
        if (null !== $plan->returned && null !== $reason = $this->project->needs($function)) {
            $plan->returned->track->fail("the code that calls this method still needs its query builder: $reason");
        }
        $edits = [];
        foreach ($tracks as $track) {
            if (null === $track->error) {
                try {
                    $edits[] = [$track, $this->edits($track, $tracks)];
                } catch (NotConvertible $e) {
                    $track->fail($e->getMessage());
                }
            }
        }
        self::propagate($tracks);
        foreach ($edits as [$track, [$replaced, $changes]]) {
            if (null !== $track->error) {
                continue;
            }
            foreach ($replaced as $node) {
                $plan->replaced[$node] = $replaced[$node];
            }
            array_push($plan->changes, ...$changes);
            if (null !== $track->holder) {
                $plan->holders[] = $track->holder;
            }
        }
        $failed = array_filter($tracks, static fn (Track $track) => null !== $track->error);
        foreach ($failed as $track) {
            $step = $track->steps[0] ?? null;
            if (null !== $track->method) {
                $plan->needs[$track->method] = (string) $track->error;
            }
            if (null !== $step) {
                $plan->failures[] = [$step->stmt, (string) $track->error];
            }
        }
        foreach ([] === $failed ? $helpers : [] as [$stmt]) {
            $plan->replaced[$stmt] = [];
            $plan->changes[] = [[$stmt], []];
        }
        if (null !== $plan->returned?->track->error) {
            $plan->returned = null;
        }
    }

    /** @return class-string|null the entity that a query returns, null when it returns values */
    private function selected(Builder $builder): ?string
    {
        if (null === $builder->dql) {
            $root = $builder->query->getRootAliases()[0] ?? '';
            $aliases = array_merge(...array_map(static fn (string $select) => preg_split('/\s*,\s*/', $select) ?: [], $builder->texts('select')));
            $entity = \in_array($root, $aliases, true) && array_all($aliases, static fn (string $alias) => 1 === preg_match('/^\w+$/', $alias)) ? $builder->query->getRootEntities()[0] ?? '' : '';
        } else {
            $entity = 1 === preg_match('/^\s*SELECT\s+(?:DISTINCT\s+)?(\w+)\b(?!\.)[^(]*?\sFROM\s+([\w\\\\]+)\s+(?:AS\s+)?\1\b/i', $builder->dql, $m) ? $m[2] : '';
        }

        return class_exists($entity) && $this->project->isEntity($entity) ? $entity : null;
    }

    /** @return list<Track> the builders whose state a builder starts from */
    private static function sources(Track $track): array
    {
        $sources = [];
        foreach ($track->steps as $step) {
            if ($step->after->source instanceof Track) {
                $sources[] = $step->after->source;
            }
        }

        return $sources;
    }

    /**
     * A builder and its copies are converted together.
     *
     * @param list<Track> $tracks
     */
    private static function propagate(array $tracks): void
    {
        do {
            $isChanged = false;
            foreach ($tracks as $track) {
                foreach (self::sources($track) as $source) {
                    if ((null === $track->error) !== (null === $source->error)) {
                        $track->fail((string) $source->error);
                        $source->fail((string) $track->error);
                        $isChanged = true;
                    }
                }
            }
        } while ($isChanged);
    }

    /** @param list<Track> $tracks */
    private function name(array $tracks, Stmt\ClassMethod|Stmt\Function_ $function): void
    {
        $used = [];
        foreach (new NodeFinder()->findInstanceOf([$function], Expr\Variable::class) as $variable) {
            $used[\is_string($variable->name) ? $variable->name : ''] = true;
        }
        $names = [];
        foreach ($tracks as $track) {
            if (null === $track->variable) {
                continue;
            }
            $name = (string) preg_replace(['/^(q|qb|queryBuilder|builder)$/i', '/(Qb|QueryBuilder|Builder)$/'], ['query', 'Query'], $track->variable);
            $track->name = $name !== $track->variable && (isset($used[$name]) || ($names[$name] ?? $track->variable) !== $track->variable) ? $track->variable : $name;
            $names[$track->name] = $track->variable;
        }
    }

    /**
     * @param list<Track> $tracks
     *
     * @return array{\SplObjectStorage<\PhpParser\Node, Expr|list<Stmt>>, list<array{list<Stmt>, list<string>}>}
     */
    private function edits(Track $track, array $tracks): array
    {
        /** @var \SplObjectStorage<\PhpParser\Node, Expr|list<Stmt>> $replaced */
        $replaced = new \SplObjectStorage();
        $steps = $this->completed($track->steps);
        $first = $steps[0] ?? throw new NotConvertible('a query builder that nothing reads');
        $ends = array_values(array_filter($steps, static fn (Step $step) => false !== $step->method));
        if ([] === $ends && !$track->isShared) {
            throw new NotConvertible('a query builder is created, and does not run');
        }
        $this->notes = [];
        $last = $steps[\count($steps) - 1];
        $changes = array_filter($steps, static fn (Step $step) => false === $step->method);
        if (!$track->isShared && 1 === \count($ends) && $last === $ends[0] && array_all($changes, static fn (Step $step) => null === $step->loop && $step->block === $first->block) && $this->isMovable($steps, $last->after)) {
            foreach ($changes as $step) {
                $replaced[$step->stmt] = [];
            }
            $replaced[$last->expr] = $this->loading($last, $this->terminal($last, fn (Builder $after, string|false|null $method) => $this->whole($after, $method), null));

            return [$replaced, [[array_column($steps, 'stmt'), array_keys($this->notes)]]];
        }
        if (null === $track->variable) {
            throw new NotConvertible('a query builder that runs several times');
        }

        $variable = new Expr\Variable($track->name);
        $lead = 0;
        while (isset($steps[$lead + 1]) && false === $steps[$lead + 1]->method && null === $steps[$lead + 1]->loop && $steps[$lead + 1]->block === $first->block && $this->isMovable(\array_slice($steps, 0, $lead + 2), $steps[$lead + 1]->after)) {
            $replaced[$steps[$lead]->stmt] = [];
            ++$lead;
        }
        $replaced[$steps[$lead]->stmt] = [$this->assigned($variable, $this->whole($steps[$lead]->after, false))];
        $stmts = array_column($steps, 'stmt');
        $notes = [[[$steps[$lead]->stmt], array_keys($this->notes)]];
        foreach (\array_slice($steps, $lead + 1) as $i => $step) {
            $this->notes = [];
            $before = $step->before ?? throw new NotConvertible('a query builder is created again');
            if (null !== $step->loop) {
                $replaced[$step->loop] = [$this->alternatives($step->loop, $variable, $before, $step->after)];
                $stmts[] = $step->loop;
            } elseif (false === $step->method) {
                $code = $this->delta($before, $step->after, $variable, false);
                $replaced[$step->stmt] = $code instanceof Expr\Variable ? [] : [$this->assigned($variable, $code)];
            } else {
                $position = $lead + 1 + $i;
                $isLast = $position === \count($steps) - 1 && $step->loops === $track->loops
                    && !array_any($tracks, static fn (Track $other) => $other->copiedAt > $position && \in_array($track, self::sources($other), true));
                if (!$isLast && ($before->conditions() !== $step->after->conditions() || $before->orders() !== $step->after->orders() || $before->limit !== $step->after->limit || $before->offset !== $step->after->offset)) {
                    throw new NotConvertible('the query that runs also changes the query builder, which is read later');
                }
                $replaced[$step->expr] = $this->loading($step, $this->terminal($step, fn (Builder $after, string|false|null $method) => $this->delta($before, $after, $variable, $method), $variable));
            }
            $notes[] = [[$step->loop ?? $step->stmt], array_keys($this->notes)];
        }

        return [$replaced, [[$stmts, []], ...$notes]];
    }

    /** Adds the relations that the code reads from the results. */
    private function loading(Step $step, Expr $query): Expr
    {
        $entity = \in_array($step->method, self::ENTITIES, true) ? $this->selected($step->after) : null;

        return null === $entity ? $query : $this->project->includes->add($step->expr, $entity, $query, self::loaded($step->after));
    }

    /** @return list<string> the paths of the relations that a query selects */
    private static function loaded(Builder $builder): array
    {
        $selected = array_merge(...array_map(static fn (string $select) => preg_split('/\s*,\s*/', $select) ?: [], $builder->texts('select')));
        $joins = $builder->joins();
        $paths = [];
        foreach (array_intersect(array_keys($joins), $selected) as $alias) {
            for ($path = []; isset($joins[$alias]); $alias = $parent) {
                [$parent, $association] = [...explode('.', $joins[$alias]->getJoin(), 2), ''];
                array_unshift($path, $association);
            }
            $paths[] = implode('.', $path);
        }

        return $paths;
    }

    /**
     * Gives to each step the parameters set by the next statements of its block.
     *
     * @param list<Step> $steps
     *
     * @return list<Step>
     */
    private function completed(array $steps): array
    {
        foreach ($steps as $i => $step) {
            foreach (\array_slice($steps, $i + 1) as $j => $next) {
                $missing = $next->block === $step->block ? array_diff_key($next->after->parameters, $step->after->parameters) : [];
                if ([] !== $missing && $this->isMovable(\array_slice($steps, $i, $j + 2), $next->after)) {
                    $step->after->parameters += $missing;
                }
            }
        }

        return $steps;
    }

    /**
     * The code that runs the query, with what replaces the paginators of Doctrine.
     *
     * @param \Closure(Builder, string|false|null): Expr $query
     * @param Expr\Variable|null                         $variable what holds the query without its limits
     */
    private function terminal(Step $step, \Closure $query, ?Expr\Variable $variable): Expr
    {
        if (Queries::PAGINATOR !== $step->method && Queries::WINDOW !== $step->method) {
            return $query($step->after, $step->method);
        }
        $all = clone $step->after;
        [$offset, $limit, $all->offset, $all->limit] = [$all->offset, $all->limit, null, null];
        $arguments = $step->expr instanceof Expr\New_ || $step->expr instanceof Expr\MethodCall ? $step->expr->args : [];
        if (Queries::PAGINATOR === $step->method) {
            $this->notes['the number of results is now read by count() on this object, and the results by foreach: see Eyrie\Results'] = true;

            $code = $query($all, null);
            unset($this->notes[QueryTranslator::LIMITED_ROWS]); // Doctrine counts the entities too

            return new Expr\New_(new Name\FullyQualified(Results::class), [new Arg($code), ...array_map(static fn (Expr $value) => new Arg(Context::copy($value)), null === $offset && null === $limit ? [] : [$offset ?? new Scalar\Int_(0), ...null === $limit ? [] : [$limit]])]);
        }
        $window = ($arguments[1] ?? null) instanceof Arg ? $arguments[1]->value : null;
        $values = $window instanceof Expr\StaticCall && $window->name instanceof Identifier && 'fromPageNumberAndSize' === $window->name->toString() ? $window->args : [];
        if (null === $variable || !$window instanceof Expr || !($values[0] ?? null) instanceof Arg || !($values[1] ?? null) instanceof Arg) {
            throw new NotConvertible('a page of OffsetPaginator whose window is in a variable');
        }
        $this->notes['WindowPage comes from doctrine/orm: replace it before you remove the package'] = true;
        $all->offset = new BinaryOp\Mul(new BinaryOp\Minus(Context::copy($values[0]->value), new Scalar\Int_(1)), Context::copy($values[1]->value));
        $all->limit = $values[1]->value;

        $code = $query($all, 'getResult');
        unset($this->notes[QueryTranslator::LIMITED_ROWS]);

        return new Expr\New_(new Name\FullyQualified('Doctrine\ORM\Tools\Pagination\WindowPage'), [
            new Arg($code),
            new Arg(new Expr\ArrowFunction(['expr' => new Expr\MethodCall(new Expr\Variable($variable->name), 'count')])),
            new Arg(Context::copy($window)),
        ]);
    }

    private function assigned(Expr\Variable $variable, Expr $query): Stmt
    {
        return new Stmt\Expression(new Expr\Assign(new Expr\Variable($variable->name), $query));
    }

    /**
     * Whether the values given to a builder are still the same where its query is written: no variable changes between.
     *
     * @param list<Step> $steps
     */
    private function isMovable(array $steps, Builder $after): bool
    {
        $function = Access::around($steps[0]->stmt, \PhpParser\Node\FunctionLike::class);
        $end = $steps[\count($steps) - 1]->expr->getEndFilePos();
        $finder = new NodeFinder();
        $assigned = [];
        foreach ($finder->findInstanceOf($function?->getStmts() ?? [], \PhpParser\Node::class) as $node) {
            foreach (self::changedBy($node) as $name) {
                $assigned[$name][] = $node->getStartFilePos();
            }
        }
        foreach (array_filter([...array_values($after->parameters), $after->offset, $after->limit]) as $value) {
            foreach ($finder->findInstanceOf([$value], Expr::class) as $read) {
                foreach ($assigned[self::nameOf($read) ?? ''] ?? [] as $position) {
                    if ($position > $value->getEndFilePos() && $position < $end) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** @return list<string> the variables and the properties that a node changes */
    private static function changedBy(\PhpParser\Node $node): array
    {
        $changed = match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignRef, $node instanceof Expr\AssignOp, $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => [$node->var],
            $node instanceof Stmt\Foreach_ => array_filter([$node->keyVar, $node->valueVar]),
            $node instanceof Stmt\Unset_ => $node->vars,
            // `$filter->reset();`
            $node instanceof Stmt\Expression && $node->expr instanceof Expr\MethodCall && !($node->expr->var instanceof Expr\Variable && 'this' === $node->expr->var->name) => [$node->expr->var],
            default => [],
        };
        $names = [];
        while (null !== $one = array_shift($changed)) {
            if ($one instanceof Expr\Array_ || $one instanceof Expr\List_) {
                array_push($changed, ...array_values(array_filter(array_map(static fn (?\PhpParser\Node\ArrayItem $item) => $item?->value, $one->items))));
            } elseif ($one instanceof Expr\ArrayDimFetch) {
                $changed[] = $one->var;
            } elseif (null !== $name = self::nameOf($one)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private static function nameOf(Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof Expr\Variable && \is_string($expr->name) => '$'.$expr->name,
            $expr instanceof Expr\PropertyFetch && $expr->name instanceof Identifier => '->'.$expr->name->toString(),
            default => null,
        };
    }

    /** The query of a builder, from its creation. */
    private function whole(Builder $builder, string|false|null $method): Expr
    {
        if (null !== $builder->start && null !== $builder->source) {
            return $this->delta($builder->start, $builder, $builder->source instanceof Track ? new Expr\Variable($builder->source->name) : Context::copy($builder->source), $method);
        }
        $query = null === $builder->dql ? $this->changed($builder, null, $method) : $builder->dql;

        return $this->translated($query, $builder, null, false === $method ? null : $method, $builder->offset, $builder->limit);
    }

    /** What a builder does since a state that the code of `$source` already has. */
    private function delta(Builder $before, Builder $after, Expr $source, string|false|null $method): Expr
    {
        $offset = $before->offset === $after->offset ? null : $after->offset;
        $limit = $before->limit === $after->limit ? null : $after->limit;
        if ((null === $after->limit && null !== $before->limit) || (null === $after->offset && null !== $before->offset)) {
            throw new NotConvertible('a limit is removed from a query that already has it');
        }
        if (null !== $after->dql) {
            if (array_any($after->parameters, static fn (Expr $value, int|string $name) => ($before->parameters[$name] ?? null) !== $value)) {
                throw new NotConvertible('a parameter is given in another statement than the query, after a condition');
            }

            return Printer::layout($this->ran($this->limited($source, $offset, $limit), $method));
        }
        $conditions = implode(' ', $before->conditions());
        foreach ($before->parameters as $name => $value) {
            if (($after->parameters[$name] ?? $value) !== $value && 1 === preg_match('/[:?]'.$name.'\b/', $conditions)) {
                throw new NotConvertible("the parameter \"$name\" changes after the condition that uses it");
            }
        }
        $query = $this->changed($after, $before, $method);
        $code = $this->translated($query, $after, $source, false === $method ? null : $method, $offset, $limit);
        $this->checkCollections($before, $after);

        return $code;
    }

    private function limited(Expr $query, ?Expr $offset, ?Expr $limit): Expr
    {
        foreach (['skip' => $offset, 'take' => $limit] as $call => $value) {
            $query = null === $value ? $query : new Expr\MethodCall($query, $call, [new Arg(Context::copy($value))]);
        }

        return $query;
    }

    private function ran(Expr $query, string|false|null $method): Expr
    {
        return match ($method) {
            false, null, 'toIterable' => $query,
            'getResult', 'getArrayResult', 'getScalarResult', 'getSingleColumnResult' => new Expr\MethodCall($query, 'toList'),
            'getOneOrNullResult' => new Expr\MethodCall($query, 'first'),
            default => throw new NotConvertible("$method() on a query kept in a variable"),
        };
    }

    /**
     * A builder of Doctrine with the parts that the code does not have yet.
     *
     * @param Builder|null      $before null when the code has nothing
     * @param string|false|null $method false when the query does not run: what it selects is written where it runs
     */
    private function changed(Builder $after, ?Builder $before, string|false|null $method): QueryBuilder
    {
        $query = clone $after->query;
        $root = $query->getRootAliases()[0] ?? throw new NotConvertible('a query builder without from()');
        $isWrite = 1 === preg_match('/^(UPDATE|DELETE)\b/', $query->getDQL());
        if ($isWrite && (null !== $before || false === $method)) {
            throw new NotConvertible('an UPDATE or a DELETE in several steps');
        }
        if (null !== $before) {
            $conditions = self::added($before->conditions(), $after->conditions(), 'orWhere() or where() after other conditions, in another statement');
            $query->resetDQLPart('where');
            [] === $conditions || $query->add('where', new Andx($conditions));
            $orders = self::added($before->orders(), $after->orders(), 'orderBy() replaces an order given in another statement');
            $query->resetDQLPart('orderBy');
            foreach ($orders as $order) {
                $query->add('orderBy', $order, true);
            }
            // the rows that an inner join leaves out are already left out
            $query->resetDQLPart('join');
            foreach ($after->joins() as $alias => $join) {
                Builder::join($query, $join, isset($before->joins()[$alias]));
            }
        }
        if (null !== $before && $before->isSelected) {
            $this->dropOrders($query, $after);
        }
        if (false === $method) {
            $query->select($root)->distinct(false);
            $query->resetDQLPart('groupBy')->resetDQLPart('having');
        } elseif ($before?->isSelected) {
            $selected = array_merge(...array_map(static fn (string $select) => preg_split('/\s*,\s*/', $select) ?: [], $after->texts('select')));
            $known = array_merge(...array_map(static fn (string $select) => preg_split('/\s*,\s*/', $select) ?: [], $before->texts('select')));
            if (array_all($selected, static fn (string $select) => 1 === preg_match('/^\w+$/', $select))) {
                $query->select($root, ...array_diff($selected, $known, [$root]));
            }
        }

        return $query;
    }

    /** Removes the orders of the collections that the query already loads: they are in the order of their primary key. */
    private function dropOrders(QueryBuilder $query, Builder $builder): void
    {
        $selected = array_merge(...array_map(static fn (string $select) => preg_split('/\s*,\s*/', $select) ?: [], $builder->texts('select')));
        $orders = self::ordersOf($query);
        $query->resetDQLPart('orderBy');
        foreach ($orders as $order) {
            $isRead = 1 === preg_match('/^\s*(\w+)\.(\w+)(?:\s+(ASC|DESC))?\s*$/i', $order, $m);
            if (!$isRead || !isset($builder->joins()[$m[1]]) || !\in_array($m[1], $selected, true) || null !== $this->path($builder, $m[1])) {
                $query->add('orderBy', $order, true);
            } elseif ('id' !== $m[2] || 'DESC' === strtoupper($m[3] ?? '')) {
                $this->notes['the collection "'.explode('.', $builder->joins()[$m[1]]->getJoin())[1].'" is no longer sorted by the query: give it an orderBy: in its attribute'] = true;
            }
        }
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     *
     * @return list<string>
     */
    private static function added(array $before, array $after, string $reason): array
    {
        return $before === \array_slice($after, 0, \count($before)) ? \array_slice($after, \count($before)) : throw new NotConvertible($reason);
    }

    /** Each `where()` looks for its own entity in a collection, and the conditions of a join are on the same one. */
    private function checkCollections(Builder $before, Builder $after): void
    {
        $new = implode(' ', self::added($before->conditions(), $after->conditions(), ''));
        foreach ($after->joins() as $alias => $join) {
            $isRead = static fn (string $conditions) => 1 === preg_match('/\b'.preg_quote($alias, '/').'\b/', $conditions);
            if ($isRead($new) && $isRead(implode(' ', $before->conditions())) && null === $this->path($after, $alias)) {
                $this->notes["the conditions on \"$alias\" can now be met by several entities of the collection, and no longer by a single one"] = true;
            }
        }
    }

    /** The path of a joined entity from the one of the FROM, null when it goes through a collection. */
    private function path(Builder $builder, string $alias): ?string
    {
        $path = [];
        $joins = $builder->joins();
        while (isset($joins[$alias])) {
            [$parent, $association] = [...explode('.', $joins[$alias]->getJoin(), 2), ''];
            if ('' === $association) {
                return null;
            }
            $path[] = [$association];
            $alias = $parent;
        }
        $class = $builder->query->getRootEntities()[0] ?? '';
        $names = [];
        foreach (array_reverse($path) as [$association]) {
            $entity = class_exists($class) ? $this->project->doctrine->getClassMetadata($class) : null;
            if (null === $entity || !$entity->hasAssociation($association) || !$entity->isSingleValuedAssociation($association)) {
                return null;
            }
            $class = $entity->getAssociationTargetClass($association);
            $names[] = $association;
        }

        return implode('.', $names);
    }

    /**
     * @param QueryBuilder|string $query  what is left to translate
     * @param Expr|null           $source what already has the rest of the query
     */
    private function translated(QueryBuilder|string $query, Builder $builder, ?Expr $source, ?string $method, ?Expr $offset, ?Expr $limit): Expr
    {
        $calls = [];
        if (null !== $builder->lock) {
            $calls[] = static fn (Expr $from): Expr => new Expr\MethodCall($from, (string) $builder->lock);
        }
        if ($query instanceof QueryBuilder) {
            $orders = self::ordersOf($query);
            if ($this->isMarked(implode(' ', $orders))) {
                $query->resetDQLPart('orderBy');
                foreach ($orders as $order) {
                    $calls[] = fn (Expr $from): Expr => $this->sorted($from, $order, $query, $builder);
                }
            }
            $query = $query->getDQL();
        }
        $this->checkMarks($query);
        $conversion = $this->project->translator->translate($query, $this->parameters($builder), $builder->database, $method, $offset, $limit);
        foreach ([...$conversion->notes, ...array_keys($builder->notes)] as $note) {
            if ($builder->isCriteria && str_starts_with($note, 'first() returns')) {
                continue; // as findOneBy() does
            }
            $this->notes[$note] = true;
        }
        $code = $this->from($conversion->code, static function (Expr $from) use ($source, $calls): Expr {
            $start = $source ?? $from;
            foreach ($calls as $call) {
                $start = $call($start);
            }

            return $start;
        }, null === $source ? null : $builder->query->getRootEntities()[0] ?? null);

        return Printer::layout($code);
    }

    /** @return list<string> */
    private static function ordersOf(QueryBuilder $query): array
    {
        $orders = [];
        $part = $query->getDQLPart('orderBy');
        foreach (\is_array($part) ? $part : [] as $order) {
            foreach ($order instanceof OrderBy ? $order->getParts() : [$order] as $text) {
                $orders[] = $text instanceof \Stringable || \is_scalar($text) ? (string) $text : '';
            }
        }

        return $orders;
    }

    /**
     * Replaces the start of a query, `$db->from(Article::class)`.
     *
     * @param \Closure(Expr): Expr $start
     */
    private function from(Expr $code, \Closure $start, ?string $entity): Expr
    {
        if ($code instanceof BinaryOp\Coalesce) {
            $code->left = $this->from($code->left, $start, $entity);

            return $code;
        }
        if ($code instanceof Expr\ArrayDimFetch && $code->var instanceof Expr\Ternary) {
            $code->var->cond = $this->from($code->var->cond, $start, $entity);

            return $code;
        }
        $outer = null;
        for ($call = $code; $call instanceof Expr\MethodCall; $call = $call->var) {
            if ($call->name instanceof Identifier && 'from' === $call->name->toString()) {
                $class = ($call->args[0] ?? null) instanceof Arg && $call->args[0]->value instanceof Expr\ClassConstFetch && $call->args[0]->value->class instanceof Name ? $call->args[0]->value->class->toString() : null;
                if (null !== $entity && ltrim($entity, '\\') !== $class) {
                    throw new NotConvertible('the query counts the rows of a joined collection, in several statements');
                }
                $new = $start($call);
                if (null === $outer) {
                    return $new;
                }
                $outer->var = $new;

                return $code;
            }
            $outer = $call;
        }

        throw new NotConvertible('the query cannot be written in several statements');
    }

    private function isMarked(string $text): bool
    {
        return 1 === preg_match('/__v\d+__/', $text);
    }

    private function checkMarks(string $dql): void
    {
        if (1 === preg_match('/__v\d+__/', (string) preg_replace('/:\w+/', '', $dql), $m)) {
            throw new NotConvertible('a part of the query is only known when the code runs: '.new \PhpParser\PrettyPrinter\Standard()->prettyPrintExpr($this->texts->marked[$m[0]]));
        }
    }

    /** An order whose property or direction is in a variable. */
    private function sorted(Expr $query, string $order, QueryBuilder $of, Builder $builder): Expr
    {
        $order = trim($order);
        $direction = 1 === preg_match('/\s+(ASC|DESC|__v\d+__)$/i', $order, $m) ? $m[1] : 'ASC';
        $path = trim(substr($order, 0, \strlen($order) - \strlen($m[0] ?? '')));
        $arguments = match (true) {
            $this->isMarked($direction) => [new Arg($this->direction($this->texts->marked[$direction]))],
            'DESC' === strtoupper($direction) => [new Arg(new Expr\ClassConstFetch(new Name\FullyQualified('SortDirection'), 'Descending'))],
            default => [],
        };
        if ($this->isMarked($path)) {
            [$alias, $property] = [...explode('.', $path, 2), ''];
            $prefix = $alias === ($of->getRootAliases()[0] ?? null) ? '' : $this->path($builder, $alias);
            if ('' === $property || null === $prefix) {
                throw new NotConvertible('the query is sorted by a part that is only known when the code runs');
            }

            return new Expr\MethodCall($query, 'orderByPath', [new Arg($this->unmarked(('' === $prefix ? '' : $prefix.'.').$property)), ...$arguments]);
        }
        $one = clone $of;
        $one->resetDQLPart('where')->resetDQLPart('having')->resetDQLPart('groupBy');
        $one->select($one->getRootAliases()[0] ?? '')->orderBy($path);
        $code = $this->project->translator->translate($one->getDQL(), $this->parameters($builder), $builder->database, null)->code;
        $sort = new NodeFinder()->findFirst([$code], static fn (\PhpParser\Node $node) => $node instanceof Expr\MethodCall && $node->name instanceof Identifier && 'orderBy' === $node->name->toString());
        if (!$sort instanceof Expr\MethodCall) {
            throw new NotConvertible('the query is sorted by a joined collection');
        }

        return new Expr\MethodCall($query, 'orderBy', [$sort->args[0], ...$arguments]);
    }

    private function direction(Expr $value): Expr
    {
        if ($this->project->types->is($value, \SortDirection::class)) {
            return Context::copy($value);
        }
        $case = static fn (string $name) => new Expr\ClassConstFetch(new Name\FullyQualified('SortDirection'), $name);

        return new Expr\Ternary(new BinaryOp\Identical(new Scalar\String_('DESC'), new Expr\FuncCall(new Name('strtoupper'), [new Arg(Context::copy($value))])), $case('Descending'), $case('Ascending'));
    }

    /** The code of a text with marks. */
    private function unmarked(string $text): Expr
    {
        $parts = preg_split('/(__v\d+__)/', $text, flags: \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
        $values = array_map(fn (string $part) => $this->isMarked($part) ? Context::copy($this->texts->marked[$part]) : new Scalar\String_($part), $parts);

        return array_reduce(\array_slice($values, 1), static fn (Expr $left, Expr $right) => new BinaryOp\Concat($left, $right), $values[0] ?? new Scalar\String_(''));
    }

    /** @return array<array-key, Parameter> */
    private function parameters(Builder $builder): array
    {
        return array_map(fn (Expr $value) => new Parameter($this->concatenated($value), $this->project->types->parameter($value, $this->project->doctrine), $this->project->types->isNullable($value), $builder->isCriteria), $builder->parameters);
    }

    /** `'%'.$word.'%'` converts a word that is an object or a number to a text, and `str_contains()` does not. */
    private function concatenated(Expr $value): Expr
    {
        if ($value instanceof BinaryOp\Concat) {
            $copy = Context::copy($value);
            \assert($copy instanceof BinaryOp\Concat);
            [$copy->left, $copy->right] = [$this->piece($value->left), $this->piece($value->right)];

            return $copy;
        }
        if ($value instanceof Scalar\InterpolatedString) {
            $pieces = array_map(fn (Expr|InterpolatedStringPart $part) => $part instanceof InterpolatedStringPart ? new Scalar\String_($part->value) : $this->piece($part), $value->parts);

            return array_reduce(\array_slice($pieces, 1), static fn (Expr $left, Expr $right) => new BinaryOp\Concat($left, $right), $pieces[0] ?? new Scalar\String_(''));
        }

        return $value;
    }

    private function piece(Expr $value): Expr
    {
        return match (true) {
            $value instanceof BinaryOp\Concat, $value instanceof Scalar\InterpolatedString => $this->concatenated($value),
            $value instanceof Scalar\String_, $this->project->types->isString($value) => $value,
            default => new Expr\Cast\String_($value),
        };
    }

    /** The conditions that a loop joins with OR: one of the values matches. */
    private function alternatives(Stmt\Foreach_ $loop, Expr\Variable $variable, Builder $before, Builder $after): Stmt
    {
        $value = $loop->valueVar;
        if ((!$loop->expr instanceof Expr\Variable && !$loop->expr instanceof Expr\PropertyFetch) || !$value instanceof Expr\Variable || !\is_string($value->name)) {
            throw new NotConvertible('orWhere() in a loop');
        }
        $query = $this->delta($before, $after, $variable, false);
        $where = $query instanceof Expr\MethodCall && $query->var instanceof Expr\Variable && ($query->args[0] ?? null) instanceof Arg ? $query->args[0]->value : null;
        $key = $loop->keyVar;
        if (!$where instanceof Expr\ArrowFunction || ($key instanceof Expr\Variable && null !== new NodeFinder()->findFirst([$where], static fn (\PhpParser\Node $node) => $node instanceof Expr\Variable && $node->name === $key->name))) {
            throw new NotConvertible('orWhere() in a loop');
        }
        $where->expr = new Expr\FuncCall(new Name('array_any'), [new Arg(Context::copy($loop->expr)), new Arg(new Expr\ArrowFunction(['params' => [new Param(new Expr\Variable($value->name))], 'expr' => $where->expr]))]);
        $hasValues = new BinaryOp\NotIdentical(new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]), Context::copy($loop->expr));

        return new Stmt\If_($hasValues, ['stmts' => [$this->assigned($variable, $query)]]);
    }
}
