<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use Eyrie\Bridge\Doctrine\QueryTranslator;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Reads the query builders and the DQL of a function: what creates them, changes them and runs them. See QueryWriter for
 * the code that replaces them.
 *
 * @internal
 */
final class Queries
{
    /** What uses a query, besides the methods that run it. */
    public const string PAGINATOR = 'paginator';
    public const string WINDOW = 'window';
    public const string PAGINATOR_CLASS = 'Doctrine\ORM\Tools\Pagination\Paginator';

    /** The methods of a builder done on the one of Doctrine. */
    private const array CHANGES = [
        'select', 'addselect', 'distinct', 'delete', 'update', 'from', 'indexby', 'join', 'innerjoin', 'leftjoin', 'set', 'where', 'andwhere', 'orwhere',
        'groupby', 'addgroupby', 'having', 'andhaving', 'orhaving', 'orderby', 'addorderby', 'resetdqlpart', 'resetdqlparts',
    ];

    /** The ones that replace what the previous turn of a loop did. */
    private const array ONCE = ['orwhere', 'orhaving', 'having', 'where', 'orderby', 'select', 'groupby', 'delete', 'update', 'from'];

    private const array RUNS = [
        'getresult', 'getarrayresult', 'getscalarresult', 'getoneornullresult', 'getsingleresult', 'getsinglescalarresult', 'getsinglecolumnresult', 'execute', 'toiterable',
    ];

    private const array CACHES = ['enableresultcache', 'usequerycache', 'setcacheable', 'setcacheregion', 'setresultcache', 'setresultcacheid', 'setresultcachelifetime', 'setresultcacheprofile', 'setquerycache', 'setquerycachelifetime', 'setlifetime', 'setcachemode', 'disableresultcache'];

    private Texts $texts;
    /** @var list<Track> */
    private array $tracks = [];
    /** @var list<array{Stmt, string, Track}> the variables that only serve to build the queries, with the one that they come from */
    private array $helpers = [];
    private Plan $plan;
    private int $loops = 0;
    private Stmt $statement;
    /** @var array<Stmt> */
    private array $block = [];

    public function __construct(private readonly Project $project)
    {
        $this->texts = new Texts($project->types);
    }

    public function plan(Stmt\ClassMethod|Stmt\Function_ $function): Plan
    {
        $this->plan = new Plan();
        $this->tracks = $this->helpers = [];
        $this->texts = new Texts($this->project->types);
        $variables = [];
        $this->block($function->stmts ?? [], $variables);
        if (null !== $this->plan->returned && Access::isImposed($function)) {
            $this->plan->returned->track->fail('the method returns a query builder to its parent class');
        }
        new QueryWriter($this->project, $this->texts)->write($this->plan, $this->tracks, $this->helpers, $function);
        $this->plan->forget($function, $this->project);

        return $this->plan;
    }

    /**
     * @param array<Stmt>          $stmts
     * @param array<string, mixed> $variables
     */
    private function block(array $stmts, array &$variables): void
    {
        foreach ($stmts as $stmt) {
            [$statement, $block] = [$this->statement ?? null, $this->block];
            [$this->statement, $this->block] = [$stmt, $stmts];
            if (!Source::hasOriginal($stmt)) {
                $this->statement($stmt, $variables);
            }
            if (null !== $statement) {
                [$this->statement, $this->block] = [$statement, $block];
            }
        }
    }

    /** @param array<string, mixed> $variables */
    private function statement(Stmt $stmt, array &$variables): void
    {
        if ($stmt instanceof Stmt\Expression) {
            $this->expression($stmt->expr, $variables);
        } elseif ($stmt instanceof Stmt\Return_) {
            if (null !== $stmt->expr) {
                $this->returned($stmt->expr, $variables);
            }
        } elseif ($stmt instanceof Stmt\If_) {
            $this->visit($stmt->cond, $variables);
            $branches = [$stmt->stmts];
            foreach ($stmt->elseifs as $elseif) {
                $this->visit($elseif->cond, $variables);
                $branches[] = $elseif->stmts;
            }
            $this->branches([...$branches, $stmt->else->stmts ?? []], $variables);
        } elseif ($stmt instanceof Stmt\Switch_) {
            $this->visit($stmt->cond, $variables);
            $this->branches([...array_map(static fn (Stmt\Case_ $case) => $case->stmts, $stmt->cases), ...array_any($stmt->cases, static fn (Stmt\Case_ $case) => null === $case->cond) ? [] : [[]]], $variables);
        } elseif ($stmt instanceof Stmt\Foreach_) {
            $this->visit($stmt->expr, $variables);
            if (!$this->alternatives($stmt, $variables)) {
                $this->loop($stmt->stmts, $variables);
            }
        } elseif ($stmt instanceof Stmt\For_ || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_) {
            foreach ($stmt instanceof Stmt\For_ ? [...$stmt->init, ...$stmt->cond, ...$stmt->loop] : [$stmt->cond] as $expr) {
                $this->visit($expr, $variables);
            }
            $this->loop($stmt->stmts, $variables);
        } elseif ($stmt instanceof Stmt\TryCatch) {
            $this->block($stmt->stmts, $variables);
            $this->branches([[], ...array_map(static fn (Stmt\Catch_ $catch) => $catch->stmts, $stmt->catches)], $variables);
            $this->block($stmt->finally->stmts ?? [], $variables);
        } elseif ($stmt instanceof Stmt\Block) {
            $this->block($stmt->stmts, $variables);
        } elseif (!$stmt instanceof Stmt\ClassLike && !$stmt instanceof Stmt\Function_) {
            $this->children($stmt, $variables);
        }
    }

    /** @param array<string, mixed> $variables */
    private function expression(Expr $expr, array &$variables): void
    {
        $name = $expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && \is_string($expr->var->name) ? $expr->var->name : null;
        $value = null === $name ? $expr : $expr->expr;
        $before = $this->current($value, $variables);
        $builder = $this->builder($value, $variables);
        if (null === $builder) {
            if (null !== $name && null !== $helper = $this->helper($value, $variables)) {
                $variables[$name] = $helper;

                return;
            }
            if (null !== $name) {
                unset($variables[$name]);
            }
            $this->visit($value, $variables, true);

            return;
        }
        $track = $builder->track;
        if (null === $name || $track->variable === $name || \in_array($name, $track->aliases, true)) {
            if (null === $track->variable) {
                $track->fail('a query builder is created, and does not run');
                $track->steps[] = $this->step($value, null, $builder);
            } else {
                $track->steps[] = $this->step($value, $before, $builder);
            }
        } elseif (null === $track->variable) {
            $track->variable = $name;
            $track->steps[] = $this->step($value, null, $builder);
            $variables[$name] = $builder;
        } elseif (!$this->isReadLater($track, $this->statement)) {
            $track->aliases[] = $name;
            $track->steps[] = $this->step($value, $before, $builder);
            $variables[$name] = $builder;
        } else {
            $track->fail("two variables hold the same query builder: \$$track->variable and \$$name");
            $variables[$name] = $builder;
        }
    }

    /** Whether the variables of a builder are read after a statement. */
    private function isReadLater(Track $track, Stmt $stmt): bool
    {
        $names = [$track->variable, ...$track->aliases];
        $function = Access::around($stmt, Node\FunctionLike::class);

        return $this->loops > $track->loops || null !== new \PhpParser\NodeFinder()->findFirst($function?->getStmts() ?? [], static fn (Node $node) => $node instanceof Expr\Variable && \in_array($node->name, $names, true) && $node->getStartFilePos() > $stmt->getEndFilePos());
    }

    private function step(Expr $expr, ?Builder $before, Builder $after, string|false|null $method = false, ?Stmt\Foreach_ $loop = null): Step
    {
        return new Step($this->statement, $this->block, $expr, $before, clone $after, $method, $this->loops, $loop);
    }

    /**
     * The state of the variable that an expression starts from, before its calls.
     *
     * @param array<string, mixed> $variables
     */
    private function current(Expr $expr, array $variables): ?Builder
    {
        while ($expr instanceof Expr\MethodCall || $expr instanceof Expr\Clone_) {
            $expr = $expr instanceof Expr\Clone_ ? $expr->expr : $expr->var;
        }
        $builder = $expr instanceof Expr\Variable && \is_string($expr->name) ? $variables[$expr->name] ?? null : null;

        return $builder instanceof Builder ? clone $builder : null;
    }

    /**
     * A variable that holds an expression of Doctrine, or the alias of a builder.
     *
     * @param array<string, mixed> $variables
     */
    private function helper(Expr $value, array $variables): mixed
    {
        if (!$value instanceof Expr\MethodCall && !$value instanceof Expr\ArrayDimFetch) {
            return null;
        }
        $builder = $this->current($value instanceof Expr\ArrayDimFetch ? $value->var : $value, $variables);
        $call = $value instanceof Expr\ArrayDimFetch ? $value->var : $value;
        $method = $call instanceof Expr\MethodCall && $call->name instanceof Identifier ? $call->name->toString() : '';
        if (null === $builder || !\in_array($method, ['expr', 'getRootAliases', 'getRootAlias'], true)) {
            return null;
        }
        $this->helpers[] = [$this->statement, $method, $builder->track];

        return $this->texts->value($value, $variables);
    }

    /** @param array<string, mixed> $variables */
    private function returned(Expr $expr, array &$variables): void
    {
        $before = $this->current($expr, $variables);
        $builder = $this->builder($expr, $variables);
        if (null === $builder) {
            $this->visit($expr, $variables, true);

            return;
        }
        if (null !== $this->plan->returned) {
            $builder->track->fail('the method returns several query builders');
        }
        $builder->track->steps[] = $this->step($expr, $before, $builder, null);
        $this->plan->returned = clone $builder;
    }

    /**
     * @param array<array<Stmt>>   $branches
     * @param array<string, mixed> $variables
     */
    private function branches(array $branches, array &$variables): void
    {
        $ends = [];
        foreach ($branches as $stmts) {
            $own = $this->forked($variables);
            $this->block($stmts, $own);
            $last = array_last($stmts);
            if (!$last instanceof Stmt\Return_ && !$last instanceof Stmt\Continue_ && !($last instanceof Stmt\Expression && $last->expr instanceof Expr\Throw_)) {
                $ends[] = $own;
            }
        }
        $this->merge($variables, $ends);
    }

    /**
     * @param array<Stmt>          $stmts
     * @param array<string, mixed> $variables
     */
    private function loop(array $stmts, array &$variables): void
    {
        ++$this->loops;
        $own = $this->forked($variables);
        $this->block($stmts, $own);
        --$this->loops;
        $this->merge($variables, [$own, $variables]);
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @return array<string, mixed>
     */
    private function forked(array $variables): array
    {
        return array_map(static fn (mixed $value) => $value instanceof Builder ? clone $value : $value, $variables);
    }

    /**
     * The state after a condition: the joins of every branch, whose conditions are already in the code.
     *
     * @param array<string, mixed>       $variables
     * @param list<array<string, mixed>> $ends
     */
    private function merge(array &$variables, array $ends): void
    {
        foreach (array_unique(array_merge(...array_map(array_keys(...), $ends))) as $name) {
            $states = array_values(array_filter(array_column($ends, $name), static fn (mixed $value) => $value instanceof Builder));
            if ([] === $states) {
                $variables[$name] ??= $ends[0][$name] ?? null;
                continue;
            }
            $track = $states[0]->track;
            if (array_any($states, static fn (Builder $state) => $state->track !== $track)) {
                foreach ($states as $state) {
                    $state->track->fail("\$$name holds a query builder or another one");
                }
                $variables[$name] = $states[0];
                continue;
            }
            usort($states, static fn (Builder $a, Builder $b) => \count($b->conditions()) <=> \count($a->conditions()));
            $merged = clone $states[0];
            foreach ($states as $state) {
                $this->mergeInto($merged, $state);
            }
            $variables[$name] = $merged;
        }
    }

    private function mergeInto(Builder $merged, Builder $state): void
    {
        foreach (array_diff_key($state->joins(), $merged->joins()) as $join) {
            Builder::join($merged->query, $join);
        }
        foreach ([] === $merged->orders() ? $state->orders() : [] as $order) {
            $merged->query->add('orderBy', $order, true);
        }
        foreach (['groupBy', 'having'] as $part) {
            if ($merged->texts($part) !== $state->texts($part)) {
                $merged->track->fail('the groups depend on a condition of the code');
            }
        }
        $selects = array_diff($state->texts('select'), $merged->texts('select'));
        $others = array_diff($merged->texts('select'), $state->texts('select'));
        if ([] !== $selects || [] !== $others) {
            array_all([...$state->texts('select'), ...$merged->texts('select')], static fn (string $select) => 1 === preg_match('/^\w+(\s*,\s*\w+)*$/', $select))
                ? [] === $selects || $merged->query->addSelect(...$selects)
                : $merged->track->fail('what is selected depends on a condition of the code');
        }
        $merged->parameters += $state->parameters;
        $merged->offset ??= $state->offset;
        $merged->limit ??= $state->limit;
        $merged->lock ??= $state->lock;
    }

    /**
     * A loop that joins conditions with OR: `foreach ($words as $i => $word) { $qb->orWhere("a.title LIKE :word$i")->setParameter("word$i", $word); }`.
     *
     * @param array<string, mixed> $variables
     */
    private function alternatives(Stmt\Foreach_ $loop, array &$variables): bool
    {
        $only = 1 === \count($loop->stmts) ? $loop->stmts[0] : null;
        $before = $only instanceof Stmt\Expression ? $this->current($only->expr, $variables) : null;
        if (!$only instanceof Stmt\Expression || null === $before || [] !== $before->conditions()) {
            return false;
        }
        $names = [];
        for ($call = $only->expr; $call instanceof Expr\MethodCall; $call = $call->var) {
            $names[] = $call->name instanceof Identifier ? strtolower($call->name->toString()) : '';
        }
        if (1 !== \count(array_keys($names, 'orwhere', true)) || [] !== array_diff($names, ['orwhere', 'setparameter'])) {
            return false;
        }
        $builder = $this->builder($only->expr, $variables);
        if (null === $builder) {
            return false;
        }
        $builder->track->steps[] = $this->step($only->expr, $before, $builder, loop: $loop);

        return true;
    }

    /**
     * Looks for the queries that run inside an expression.
     *
     * @param array<string, mixed> $variables
     */
    private function visit(Expr $expr, array &$variables, bool $isKnown = false): void
    {
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            $this->nested($expr, $variables);

            return;
        }
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && \in_array(strtolower($expr->name->toString()), self::RUNS, true)) {
            $before = $this->current($expr->var, $variables);
            if (null !== $builder = $this->builder($expr->var, $variables)) {
                $builder->track->steps[] = $this->step($expr, $before, $builder, $this->method($expr, $builder));

                return;
            }
        } elseif (null !== $run = $this->paginated($expr)) {
            [$query, $method] = $run;
            $before = $this->current($query, $variables);
            if (null !== $builder = $this->builder($query, $variables)) {
                $builder->track->isShared = $builder->track->isShared || self::WINDOW === $method;
                $builder->track->steps[] = $this->step($expr, $before, $builder, $method);

                return;
            }
        } elseif ($expr instanceof Expr\MethodCall && $this->found($expr, $variables)) {
            return;
        } elseif ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && \in_array($expr->name->toString(), ['createNativeQuery', 'getConnection'], true) && $this->project->access->isManager($expr->var)) {
            $this->plan->failures[] = [$this->statement, 'native SQL: see fromSql(), fetchAll() and execute() of Eyrie\Database'];
        } elseif (!$isKnown && null !== $builder = $this->builder($expr, $variables)) {
            $builder->track->fail('the query builder is given to other code');
            $builder->track->steps[] = $this->step($expr, null, $builder);

            return;
        }
        $this->children($expr, $variables);
    }

    /** @return array{Expr, string}|null the query given to a paginator of Doctrine */
    private function paginated(Expr $expr): ?array
    {
        $first = ($expr instanceof Expr\New_ || $expr instanceof Expr\MethodCall) && ($expr->args[0] ?? null) instanceof Arg ? $expr->args[0]->value : null;
        if (null === $first) {
            return null;
        }
        if ($expr instanceof Expr\New_) {
            return $this->project->types->is($expr, self::PAGINATOR_CLASS) ? [$first, self::PAGINATOR] : null;
        }

        return $expr->name instanceof Identifier && 'paginate' === $expr->name->toString() && $this->project->types->is($expr->var, 'Doctrine\ORM\Tools\Pagination\OffsetPaginator') ? [$first, self::WINDOW] : null;
    }

    /**
     * Converts a call of find(), findBy()... of a manager, or of a repository that the project does not declare.
     *
     * @param array<string, mixed> $variables
     */
    private function found(Expr\MethodCall $call, array &$variables): bool
    {
        $found = new Finders($this->project, $this->texts)->read($call);
        $class = $this->project->access->ownRepository($call->var);
        if (null === $found) {
            if ($call->name instanceof Identifier && isset(Finders::METHODS[$call->name->toLowerString()]) && $this->project->access->isRepository($call->var)) {
                if (null === $class) {
                    $this->plan->failures[] = [$this->statement, "the arguments of {$call->name->toString()}() are not in the call"];
                } else {
                    $this->project->finders[strtolower($class)] = true; // the trait accepts the same arguments
                }
            }

            return false;
        }
        [$entity, $finder, $args] = $found;
        $isLocked = 'find' === $finder && isset($args[1]) && null === $this->project->access->method($call);
        if (null !== $class && !$isLocked) {
            $this->project->finders[strtolower($class)] = true;
            if (null !== $entity && 'count' !== $finder) {
                $this->plan->loads[$call] = [$entity, 'findall' === $finder || 'findby' === $finder];
            }
            $magic = $call->name instanceof Identifier && 1 === preg_match('/^(findBy|findOneBy|countBy)[A-Z]/', $call->name->toString(), $m) ? $m[1] : null;
            $include = null === $entity ? null : $this->project->includes->argument($call, $entity);
            if (null !== $magic || null !== $include) {
                $name = match ($magic) {
                    'countBy' => 'count',
                    default => $magic ?? $call->name,
                };
                $this->plan->replaced[$call] = new Expr\MethodCall(Context::copy($call->var), $name, [...array_map(static fn (Expr $value) => new Arg(Context::copy($value)), $args), ...null === $include ? [] : [$include]]);
                $this->plan->changes[] = [[$this->statement], []];
            }
            $this->children($call, $variables);

            return true;
        }
        $track = $this->track();
        $step = new Step($this->statement, $this->block, $call, null, new Builder(new QueryBuilder($this->project->doctrine), $track, $call));
        $track->steps[] = $step;
        try {
            null !== $entity || throw new NotConvertible("the entity of $finder() is not found");
            $database = $this->project->access->database($call->var);
            $track->holder = $this->project->access->found();
            $track->steps[0] = $this->step($call, null, new Finders($this->project, $this->texts)->builder($entity, $finder, $args, $database, $track), Finders::METHODS[$finder]);
        } catch (NotConvertible $e) {
            $track->fail($e->getMessage());
        }
        foreach ($args as $arg) {
            $this->visit($arg, $variables);
        }

        return true;
    }

    /** @param array<string, mixed> $variables */
    private function children(Node $node, array &$variables): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            foreach (\is_array($child) ? $child : [$child] as $value) {
                if ($value instanceof Expr) {
                    $this->visit($value, $variables);
                } elseif ($value instanceof Node && !$value instanceof Stmt) {
                    $this->children($value, $variables);
                }
            }
        }
    }

    /**
     * A closure has its own variables: the builders of the function around it are not followed in it.
     *
     * @param array<string, mixed> $variables
     */
    private function nested(Expr\Closure|Expr\ArrowFunction $closure, array $variables): void
    {
        $own = array_filter($variables, static fn (mixed $value) => !$value instanceof Builder);
        foreach ($variables as $name => $value) {
            if ($value instanceof Builder && new \PhpParser\NodeFinder()->findFirst([$closure], static fn (Node $node) => $node instanceof Expr\Variable && $node->name === $name)) {
                $value->track->fail('the query builder is read by a closure');
            }
        }
        if ($closure instanceof Expr\Closure) {
            $returned = $this->plan->returned;
            $this->block($closure->stmts, $own);
            if ($returned !== $this->plan->returned) {
                $this->plan->returned?->track->fail('a closure returns the query builder to other code');
                $this->plan->returned = $returned;
            }

            return;
        }
        if (null === $builder = $this->builder($closure->expr, $own)) {
            $this->visit($closure->expr, $own, true);
        } else {
            $builder->track->fail('a closure returns the query builder to other code');
            $builder->track->steps[] = $this->step($closure->expr, null, $builder);
        }
    }

    private function method(Expr\MethodCall $run, Builder $builder): string
    {
        $name = $run->name instanceof Identifier ? $run->name->toString() : '';
        $arg = $run->args[0] ?? null;
        if (!$arg instanceof Arg) {
            return $name;
        }
        if ('execute' === $name || 'toIterable' === $name) {
            $builder->track->fail("$name() receives parameters, or reads the results in another form than objects");

            return $name;
        }
        $mode = $this->texts->value($arg->value, []);
        if ('getResult' === $name) {
            return match ($mode) {
                Query::HYDRATE_OBJECT => 'getResult',
                Query::HYDRATE_ARRAY => 'getArrayResult',
                Query::HYDRATE_SCALAR => 'getScalarResult',
                Query::HYDRATE_SINGLE_SCALAR => 'getSingleScalarResult',
                Query::HYDRATE_SCALAR_COLUMN => 'getSingleColumnResult',
                default => $this->failed($builder, $name),
            };
        }
        if (Query::HYDRATE_SINGLE_SCALAR === $mode && 'getSingleResult' === $name) {
            return 'getSingleScalarResult';
        }
        if (Query::HYDRATE_SINGLE_SCALAR === $mode && 'getOneOrNullResult' === $name) {
            return QueryTranslator::SCALAR_OR_NULL;
        }

        return Query::HYDRATE_OBJECT === $mode ? $name : $this->failed($builder, $name);
    }

    private function failed(Builder $builder, string $method): string
    {
        $builder->track->fail("$method() reads the results in another form than objects");

        return $method;
    }

    /**
     * The builder that an expression gives, after its calls: null when it is something else.
     *
     * @param array<string, mixed> $variables
     */
    private function builder(Expr $expr, array &$variables): ?Builder
    {
        if ($expr instanceof Expr\Variable) {
            $value = \is_string($expr->name) ? $variables[$expr->name] ?? null : null;

            return $value instanceof Builder ? $value : null;
        }
        if ($expr instanceof Expr\Clone_) {
            $builder = $this->builder($expr->expr, $variables);
            if (null === $builder) {
                return null;
            }
            $copy = clone $builder;
            $copy->start = clone $builder;
            $copy->source = $builder->track;
            $copy->track = $this->track();
            $builder->track->isShared = true;
            $copy->track->copiedAt = \count($builder->track->steps);

            return $copy;
        }
        $name = $expr instanceof Expr\MethodCall ? $expr->name : null;
        if (!$expr instanceof Expr\MethodCall || !$name instanceof Identifier) {
            return null;
        }
        $method = strtolower($name->toString());
        if (\in_array($method, ['createquerybuilder', 'createquery', 'createnamedquery'], true) && null !== $builder = $this->created($expr, $method)) {
            return $builder;
        }
        if (\in_array($method, ['expr', 'getrootaliases', 'getrootalias', 'getentitymanager', ...self::RUNS], true)) {
            return null;
        }
        $builder = $this->builder($expr->var, $variables);
        if (null !== $builder?->track->error) {
            return $builder;
        }
        if (null !== $builder) {
            try {
                $this->change($builder, $method, $expr, $variables);
            } catch (NotConvertible $e) {
                $builder->track->fail($e->getMessage());
            } catch (\RuntimeException|\LogicException|\TypeError $e) {
                $builder->track->fail('Doctrine refuses '.$name->toString().'(): '.$e->getMessage());
            }

            return $builder;
        }

        return $this->project->types->is($expr, QueryBuilder::class, Query::class) ? $this->called($expr) : null;
    }

    private function track(): Track
    {
        return $this->tracks[] = new Track(loops: $this->loops);
    }

    private function created(Expr\MethodCall $call, string $method): ?Builder
    {
        $entity = 'createquerybuilder' === $method ? $this->project->access->repositoryEntity($call->var) : null;
        if (null === $entity && !$this->project->access->isManager($call->var)) {
            return null;
        }
        $track = $this->track();
        try {
            $database = $this->project->access->database($call->var);
            $track->holder = $this->project->access->found();
        } catch (NotConvertible $e) {
            $track->fail($e->getMessage());
            $database = new Expr\Variable('db');
        }
        $builder = new Builder(new QueryBuilder($this->project->doctrine), $track, $database);
        try {
            $arguments = $this->texts->arguments($call->args, []);
            if ('createquery' === $method) {
                $builder->dql = \is_string($arguments[0] ?? null) ? $arguments[0] : throw new NotConvertible('createQuery() without its query');
            } elseif ('createnamedquery' === $method) {
                throw new NotConvertible('a named query');
            } elseif (null !== $entity) {
                $alias = \is_string($arguments[0] ?? null) ? $arguments[0] : throw new NotConvertible('createQueryBuilder() without an alias');
                !isset($arguments[1]) || throw new NotConvertible('results with keys (indexBy)');
                $builder->query->select($alias)->from($entity, $alias);
            }
        } catch (NotConvertible $e) {
            $track->fail($e->getMessage());
        }

        return $builder;
    }

    /** The query that another method of the project returns. */
    private function called(Expr\MethodCall $call): Builder
    {
        $key = $this->project->access->method($call);
        $start = null === $key ? null : $this->project->returned($key);
        $builder = null === $start ? new Builder(new QueryBuilder($this->project->doctrine), new Track(), $call) : clone $start;
        $builder->track = $this->track();
        if (null === $key || null === $start) {
            $reason = $this->project->kept[(string) $key] ?? '';
            $builder->track->fail('' !== $reason ? $reason : 'the query builder comes from '.($call->name instanceof Identifier ? $call->name->toString() : '').'(), which is left as it was');

            return $builder;
        }
        $builder->track->method = $key;
        $builder->start = clone $start;
        $builder->start->isSelected = true;
        $builder->source = $call;
        $builder->isSelected = true;
        $builder->parameters = [];
        $builder->notes = [];

        return $builder;
    }

    /** @param array<string, mixed> $variables */
    private function change(Builder $builder, string $method, Expr\MethodCall $call, array $variables): void
    {
        $value = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
        if (\in_array($method, self::CHANGES, true)) {
            if ($this->loops > $builder->track->loops && \in_array($method, self::ONCE, true)) {
                throw new NotConvertible($call->name instanceof Identifier ? "{$call->name->toString()}() in a loop" : 'a loop');
            }
            $direction = ($call->args[1] ?? null) instanceof Arg ? $this->texts->value($call->args[1]->value, $variables) : null;
            if (\in_array($method, ['orderby', 'addorderby'], true) && \is_string($direction) && isset($this->texts->marked[$direction]) && null !== $value) {
                $builder->query->add('orderBy', $this->texts->text($value, $variables).' '.$direction, 'addorderby' === $method);

                return;
            }
            null === $builder->dql || throw new NotConvertible("$method() on a query");
            new \ReflectionMethod(QueryBuilder::class, $method)->invokeArgs($builder->query, $this->texts->arguments($call->args, $variables));

            return;
        }
        if (\in_array($method, self::CACHES, true)) {
            if (str_contains($method, 'resultcache') && 'disableresultcache' !== $method) {
                $builder->notes['the results are no longer cached: use the cache of the framework'] = true;
            }

            return;
        }
        match ($method) {
            'getquery' => null,
            'setparameter' => $this->parameter($builder, $this->texts->arguments(\array_slice($call->args, 0, 1), $variables)[0] ?? null, ($call->args[1] ?? null) instanceof Arg ? $call->args[1]->value : null),
            'setparameters' => $this->parameters($builder, $value, $variables),
            'setmaxresults' => $builder->limit = Finders::limit($value),
            'setfirstresult' => $builder->offset = Finders::limit($value),
            'setlockmode' => $builder->lock = Finders::lock(null === $value ? null : $this->texts->value($value, [])),
            default => throw new NotConvertible('no equivalent for '.($call->name instanceof Identifier ? $call->name->toString() : '').'()'),
        };
    }

    private function parameter(Builder $builder, mixed $name, ?Expr $value): void
    {
        $builder->parameters[\is_int($name) ? $name : ltrim(\is_string($name) ? $name : throw new NotConvertible('a parameter without a name'), ':')] = $value ?? throw new NotConvertible('a parameter without a value');
    }

    /** @param array<string, mixed> $variables */
    private function parameters(Builder $builder, ?Expr $list, array $variables): void
    {
        if ($list instanceof Expr\New_ && ($list->args[0] ?? null) instanceof Arg) {
            $list = $list->args[0]->value;
        }
        $builder->parameters = [];
        foreach ($list instanceof Expr\Array_ ? $list->items : throw new NotConvertible('the parameters are in a variable') as $item) {
            $created = $item->value;
            if ($created instanceof Expr\New_ && $created->class instanceof Name && ($created->args[0] ?? null) instanceof Arg && ($created->args[1] ?? null) instanceof Arg) {
                $this->parameter($builder, $this->texts->value($created->args[0]->value, $variables), $created->args[1]->value);
            } else {
                $this->parameter($builder, null === $item->key ? throw new NotConvertible('the parameters are in a variable') : $this->texts->value($item->key, $variables), $created);
            }
        }
    }
}
