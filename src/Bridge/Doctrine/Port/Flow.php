<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\Common\Collections\Collection;
use Doctrine\Persistence\ObjectManager;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Follows the entities through the functions of the project: where they come from, which relations are read, what changes
 * them, and what writes them. The order of the code is kept, and both branches of a condition are followed.
 *
 * @internal
 */
final class Flow
{
    /** The functions that return the same elements. */
    private const array SAME_ITEMS = ['array_values', 'array_filter', 'array_reverse', 'array_slice', 'array_unique', 'array_merge', 'iterator_to_array', 'array_replace', 'array_diff', 'array_diff_key', 'array_intersect_key', 'array_udiff', 'array_column', 'array_chunk'];
    private const array ONE_ITEM = ['reset', 'end', 'current', 'next', 'array_shift', 'array_pop', 'array_first', 'array_last', 'array_find'];

    /** The methods of a Collection of Doctrine that return some of its elements. */
    private const array SOME = ['toarray', 'getvalues', 'filter', 'matching', 'slice', 'getiterator', 'partition'];
    private const array ONE = ['first', 'last', 'current', 'next', 'get', 'offsetget', 'findfirst', 'reduce'];

    /** @var array<string, Root> the entities that a method creates, by call */
    private array $created = [];
    /** @var array<string, Root> the parameters without a type, by the entity that the code checks */
    private array $narrowed = [];
    /** @var array<string, Summary> by function */
    public private(set) array $summaries = [];
    /** @var \SplObjectStorage<Expr, list<Path>> the entities that an expression gives */
    private \SplObjectStorage $paths;
    private Summary $summary;
    private string $function = '';
    private Stmt $statement;

    public function __construct(private readonly Project $project)
    {
        $this->paths = new \SplObjectStorage();
    }

    public function run(): void
    {
        $this->project->templates?->follow($this);
        foreach (array_keys($this->project->methods) as $method) {
            $this->summary($method);
        }
        $this->project->templates?->components();
    }

    public function summary(string $method): Summary
    {
        if (isset($this->summaries[$method])) {
            return $this->summaries[$method]; // of the calls already seen, for a method that calls itself
        }
        $outer = isset($this->summary) ? [$this->summary, $this->function, $this->statement ?? null] : null;
        $this->summaries[$method] = $this->summary = new Summary();
        $this->function = $method;
        $function = $this->project->methods[$method];
        $variables = [];
        if ($function instanceof Stmt\ClassMethod) {
            $class = Access::nameOf(Access::around($function, Stmt\ClassLike::class));
            $variables['this'] = new Value([new Path(new Root(Origin::This, null !== $class && class_exists($class) && $this->project->isEntity($class) ? $class : null, $method))]);
        }
        foreach (array_values($function->params) as $i => $param) {
            if ($param->var instanceof Expr\Variable && \is_string($param->var->name)) {
                $variables[$param->var->name] = $this->parameter($param, $i);
            }
        }
        foreach ($function->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $subject = 'IsGranted' === $attribute->name->getLast() ? array_find($attribute->args, static fn (Arg $arg, int $i) => 'subject' === ($arg->name?->toString() ?? (1 === $i ? 'subject' : ''))) : null;
                if ($subject?->value instanceof Scalar\String_ && isset($variables[$subject->value->value])) {
                    $this->statement = $function;
                    $this->granted($subject->value, $variables[$subject->value->value]);
                }
            }
        }
        $this->block($function->stmts ?? [], $variables);
        $this->rendered($function);
        $summary = $this->summary;
        if (null !== $outer) {
            [$this->summary, $this->function] = $outer;
            if (null !== $outer[2]) {
                $this->statement = $outer[2];
            }
        }

        return $summary;
    }

    private function parameter(Node\Param $param, int $position): Value
    {
        $root = new Root(Origin::Parameter, $this->entityOf($param->var, $param->type), $this->function, $position);
        $root->variable = $param->var instanceof Expr\Variable && \is_string($param->var->name) ? $param->var->name : null;
        $path = new Path($root);

        return new Value([$path], [new Path($root, [Path::ITEM])]);
    }

    /** @return class-string|null */
    private function entityOf(?Expr $expr, ?Node $type = null): ?string
    {
        $classes = null === $expr ? [] : [...$this->project->types->classes($expr), ...$this->project->types->values($expr)];
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }
        if ($type instanceof Name) {
            $classes[] = Source::name($type);
        }
        foreach ($classes as $class) {
            if ($this->project->isEntity($class) && class_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The entity at the end of a path.
     *
     * @return class-string|null
     */
    public function classOf(Path $path): ?string
    {
        $class = $this->rootClass($path->root);
        foreach ($path->steps as $step) {
            if (Path::ITEM === $step) {
                continue;
            }
            $metadata = null !== $class && $this->project->isEntity($class) ? $this->project->doctrine->getClassMetadata($class) : null;
            if (null === $metadata || !$metadata->hasAssociation($step)) {
                return null;
            }
            $class = $metadata->getAssociationTargetClass($step);
        }

        return $class;
    }

    /** @return class-string|null */
    private function rootClass(Root $root, int $depth = 0): ?string
    {
        if (null !== $root->class || 5 < $depth) {
            return $root->class;
        }
        foreach ([...$root->sources, ...$root->items] as $source) {
            $class = [] === $source->steps || [Path::ITEM] === $source->steps ? $this->rootClass($source->root, $depth + 1) : $this->classOf($source);
            if (null !== $class) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Where an entity comes from, through the variables, and through the code that calls the method.
     *
     * @return list<Path>
     */
    public function origins(Path $path, bool $withCallers = true, int $depth = 0): array
    {
        $root = $path->root;
        if (5 < $depth) {
            return [$path];
        }
        $found = [];
        if (Origin::Variable === $root->origin) {
            $isItem = Path::ITEM === ($path->steps[0] ?? null);
            foreach ($isItem ? $root->items : $root->sources as $source) {
                $next = $source->with($isItem ? \array_slice($path->steps, 1) : $path->steps);
                array_push($found, ...null === $next ? [] : $this->origins($next, $withCallers, $depth + 1));
            }
        } elseif (Origin::Created === $root->origin && isset($root->assigned[$path->steps[0] ?? ''])) {
            foreach ($root->assigned[$path->steps[0]]->paths as $given) {
                $next = $given->with(\array_slice($path->steps, 1));
                array_push($found, ...null === $next ? [] : $this->origins($next, $withCallers, $depth + 1));
            }
        } elseif (Origin::Parameter === $root->origin && $withCallers) {
            foreach ($this->summaries as $summary) {
                foreach ($summary->calls as [$method, $arguments]) {
                    foreach ($method === $root->function ? ($arguments[$root->position ?? 0] ?? new Value())->paths : [] as $given) {
                        $next = $given->with($path->steps);
                        array_push($found, ...null === $next ? [] : $this->origins($next, true, $depth + 1));
                    }
                }
            }
        }

        return [] === $found ? [$path] : Value::unique($found);
    }

    /** Whether an expression only gives entities that the database holds, as far as the code tells. */
    public function isLoaded(Expr $expr): bool
    {
        $origins = array_merge(...array_map($this->origins(...), $this->paths[$expr] ?? []));

        return [] !== $origins && array_all($origins, function (Path $origin): bool {
            $function = Origin::Parameter === $origin->root->origin ? $this->project->methods[$origin->root->function] ?? null : null;

            return Origin::Loaded === $origin->root->origin || ($function instanceof Stmt\ClassMethod && Access::isAction($function));
        });
    }

    // Statements

    /**
     * @param array<Stmt>          $stmts
     * @param array<string, Value> $variables
     */
    private function block(array $stmts, array &$variables): void
    {
        foreach ($stmts as $stmt) {
            $outer = $this->statement ?? $stmt;
            $this->statement = $stmt;
            $this->statement($stmt, $variables);
            $this->statement = $outer;
        }
    }

    /** @param array<string, Value> $variables */
    private function statement(Stmt $stmt, array &$variables): void
    {
        if ($stmt instanceof Stmt\Return_) {
            if (null !== $stmt->expr) {
                $this->summary->returned = Value::union($this->summary->returned, $this->value($stmt->expr, $variables));
            }
        } elseif ($stmt instanceof Stmt\If_) {
            $this->value($stmt->cond, $variables);
            $branches = [$stmt->stmts];
            foreach ($stmt->elseifs as $elseif) {
                $this->value($elseif->cond, $variables);
                $branches[] = $elseif->stmts;
            }
            $this->branches([...$branches, $stmt->else->stmts ?? []], $variables);
        } elseif ($stmt instanceof Stmt\Switch_) {
            $this->value($stmt->cond, $variables);
            $this->branches([[], ...array_map(static fn (Stmt\Case_ $case) => $case->stmts, array_values($stmt->cases))], $variables);
        } elseif ($stmt instanceof Stmt\Foreach_) {
            $list = $this->value($stmt->expr, $variables);
            $own = $variables;
            if (null !== $stmt->keyVar) {
                $this->assign($stmt->keyVar, new Value(), $own, $stmt->expr);
            }
            $this->assign($stmt->valueVar, $this->read($list, $stmt->expr), $own, $stmt->expr, true);
            $this->block($stmt->stmts, $own);
            $variables = $this->merged($variables, $own);
        } elseif ($stmt instanceof Stmt\For_ || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Do_) {
            foreach ($stmt instanceof Stmt\For_ ? [...$stmt->init, ...$stmt->cond, ...$stmt->loop] : [$stmt->cond] as $expr) {
                $this->value($expr, $variables);
            }
            $this->branches([[], $stmt->stmts], $variables);
        } elseif ($stmt instanceof Stmt\TryCatch) {
            $this->block($stmt->stmts, $variables);
            $this->branches([[], ...array_map(static fn (Stmt\Catch_ $catch) => $catch->stmts, array_values($stmt->catches))], $variables);
            $this->block($stmt->finally->stmts ?? [], $variables);
        } elseif ($stmt instanceof Stmt\Unset_) {
            foreach ($stmt->vars as $var) {
                $this->written($var, null, $variables);
            }
        } elseif (!$stmt instanceof Stmt\ClassLike && !$stmt instanceof Stmt\Function_) {
            $this->children($stmt, $variables);
        }
    }

    /** The elements of a list that a loop goes through. */
    private function read(Value $list, Expr $expr): Value
    {
        return $list->isEmpty() ? $this->unknown($expr, true) : $list->item();
    }

    /**
     * @param list<array<Stmt>>    $branches
     * @param array<string, Value> $variables
     */
    private function branches(array $branches, array &$variables): void
    {
        $ends = [];
        foreach ($branches as $stmts) {
            $own = $variables;
            $this->block($stmts, $own);
            $last = array_last($stmts);
            if (!$last instanceof Stmt\Return_ && !$last instanceof Stmt\Continue_ && !($last instanceof Stmt\Expression && $last->expr instanceof Expr\Throw_)) {
                $ends[] = $own;
            }
        }
        $variables = [] === $ends ? $variables : $this->merged(...$ends);
    }

    /**
     * @param array<string, Value> ...$ends
     *
     * @return array<string, Value>
     */
    private function merged(array ...$ends): array
    {
        $merged = [];
        foreach ($ends as $variables) {
            foreach ($variables as $name => $value) {
                $merged[$name] = isset($merged[$name]) ? Value::union($merged[$name], $value) : $value;
            }
        }

        return $merged;
    }

    /** @param array<string, Value> $variables */
    private function children(Node $node, array &$variables): Value
    {
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            foreach (\is_array($child) ? $child : [$child] as $value) {
                if ($value instanceof Expr) {
                    $this->value($value, $variables);
                } elseif ($value instanceof Stmt) {
                    $this->block([$value], $variables);
                } elseif ($value instanceof Node) {
                    $this->children($value, $variables);
                }
            }
        }

        return new Value();
    }

    // Expressions

    /** @param array<string, Value> $variables */
    private function value(Expr $expr, array &$variables): Value
    {
        $value = $this->evaluated($expr, $variables);
        if ([] !== $value->paths) {
            $this->paths[$expr] = Value::unique([...$this->paths[$expr] ?? [], ...$value->paths]);
        }
        $classes = array_values(array_unique(array_filter(array_map($this->classOf(...), $value->paths))));
        if (1 === \count($classes)) {
            $isCollection = array_map($this->isCollection(...), $value->paths);
            if (!\in_array(true, $isCollection, true)) {
                $this->project->types->learn($expr, $classes);
            } elseif (!\in_array(false, $isCollection, true)) {
                $this->project->types->learn($expr, [Collection::class], $classes);
            }
        } elseif ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && \in_array($expr->name->toLowerString(), ['map', 'filter', 'matching'], true) && $this->project->types->is($expr->var, Collection::class)) {
            $this->project->types->learn($expr, [Collection::class]);
        }

        return $value;
    }

    /** Whether a path ends with the whole collection. */
    private function isCollection(Path $path): bool
    {
        $property = array_last($path->steps);
        $class = null === $property || Path::ITEM === $property ? null : $this->classOf(new Path($path->root, \array_slice($path->steps, 0, -1)));

        return null !== $class && $this->project->doctrine->getClassMetadata($class)->isCollectionValuedAssociation((string) $property);
    }

    /** @param array<string, Value> $variables */
    private function evaluated(Expr $expr, array &$variables): Value
    {
        return match (true) {
            $expr instanceof Expr\Variable => \is_string($expr->name) && isset($variables[$expr->name]) ? $this->narrowed($variables[$expr->name], $expr) : new Value(),
            $expr instanceof Expr\Assign, $expr instanceof Expr\AssignRef => $this->assigned($expr, $variables),
            $expr instanceof Expr\AssignOp\Coalesce => $this->assign($expr->var, Value::union($this->value($expr->var, $variables), $this->value($expr->expr, $variables)), $variables, $expr->expr),
            $expr instanceof Expr\AssignOp => $this->changed($expr->var, $expr->expr, $variables),
            $expr instanceof Expr\PreInc, $expr instanceof Expr\PostInc, $expr instanceof Expr\PreDec, $expr instanceof Expr\PostDec => $this->changed($expr->var, null, $variables),
            $expr instanceof Expr\PropertyFetch, $expr instanceof Expr\NullsafePropertyFetch => $this->property($expr, $variables),
            $expr instanceof Expr\MethodCall, $expr instanceof Expr\NullsafeMethodCall => $this->called($expr, $variables),
            $expr instanceof Expr\StaticCall => $this->applied($expr, null, $variables) ?? $this->unknown($expr),
            $expr instanceof Expr\FuncCall => $this->function($expr, $variables),
            $expr instanceof Expr\New_ => $this->created($expr, $variables),
            $expr instanceof Expr\Array_ => $this->list($expr, $variables),
            $expr instanceof Expr\ArrayDimFetch => $this->element($expr, $variables),
            $expr instanceof Expr\Ternary => $this->chosen([$expr->if ?? $expr->cond, $expr->else], $variables, $expr->cond),
            $expr instanceof Expr\BinaryOp\Coalesce => $this->chosen([$expr->left, $expr->right], $variables),
            $expr instanceof Expr\Match_ => $this->chosen(array_map(static fn (Node\MatchArm $arm) => $arm->body, array_values($expr->arms)), $variables, $expr->cond, ...array_merge(...array_map(static fn (Node\MatchArm $arm) => $arm->conds ?? [], $expr->arms))),
            $expr instanceof Expr\Closure, $expr instanceof Expr\ArrowFunction => $this->closure($expr, [], $variables),
            $expr instanceof Expr\Clone_, $expr instanceof Expr\Cast\Array_, $expr instanceof Expr\ErrorSuppress => $this->value($expr->expr, $variables),
            default => $this->children($expr, $variables),
        };
    }

    /** The entity that the code checked before: `$subject instanceof Article && $subject->author`. */
    private function narrowed(Value $value, Expr\Variable $variable): Value
    {
        $root = 1 === \count($value->paths) && [] === $value->paths[0]->steps ? $value->paths[0]->root : null;
        $class = Origin::Parameter === $root?->origin && null === $root->class ? $this->entityOf($variable) : null;
        if (null === $root || null === $class) {
            return $value;
        }
        $known = $this->narrowed[spl_object_id($root).$class] ??= new Root(Origin::Parameter, $class, $root->function, $root->position);
        $known->variable = $root->variable;

        return new Value([new Path($known)], [new Path($known, [Path::ITEM])]);
    }

    /**
     * @param list<Expr>           $choices
     * @param array<string, Value> $variables
     */
    private function chosen(array $choices, array &$variables, Expr ...$conditions): Value
    {
        foreach ($conditions as $condition) {
            $this->value($condition, $variables);
        }

        return Value::union(...array_map(fn (Expr $choice) => $this->value($choice, $variables), $choices));
    }

    /** An entity whose origin is not followed, from the type of the expression. */
    private function unknown(Expr $expr, bool $isItem = false): Value
    {
        $entity = $this->entityOf($expr);
        if (null === $entity) {
            return new Value();
        }
        $root = new Root(Origin::Unknown, $entity, $this->function, expr: $expr);

        return $isItem || [] !== $this->project->types->classes($expr) && $this->project->isEntity($this->project->types->classes($expr)[0]) ? new Value([new Path($root)]) : new Value([], [new Path($root)]);
    }

    /** @param array<string, Value> $variables */
    private function assigned(Expr\Assign|Expr\AssignRef $assign, array &$variables): Value
    {
        return $this->assign($assign->var, $this->value($assign->expr, $variables), $variables, $assign->expr);
    }

    /**
     * @param array<string, Value> $variables
     * @param bool                 $isItem    whether the variable goes through the elements of the expression
     */
    private function assign(Expr $to, Value $value, array &$variables, Expr $from, bool $isItem = false): Value
    {
        if ($to instanceof Expr\Variable && \is_string($to->name)) {
            $isAlias = !$isItem && ($from instanceof Expr\Variable || $from instanceof Expr\PropertyFetch || $from instanceof Expr\Array_);

            return $variables[$to->name] = $isAlias || $value->isEmpty() ? $value : $this->named($to->name, $value);
        }
        if ($to instanceof Expr\List_ || $to instanceof Expr\Array_) {
            foreach ($to->items as $i => $item) {
                if (null !== $item) {
                    $key = $item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_ ? (string) $item->key->value : (string) $i;
                    $this->assign($item->value, $value->keys[$key] ?? $value->item(), $variables, $from);
                }
            }

            return $value;
        }
        $this->written($to, $value, $variables);

        return $value;
    }

    /** Gives a name to what has none in this function. */
    private function named(string $variable, Value $value): Value
    {
        $only = 1 === \count([...$value->paths, ...$value->items]) ? ($value->paths[0] ?? $value->items[0]) : null;
        if (null !== $only && [] === $only->steps && $only->root->function === $this->function && null === $only->root->variable && Origin::Created === $only->root->origin && [] !== $value->paths) {
            $only->root->variable = $variable;
            $only->root->stmt = $this->statement;

            return $value;
        }
        if ([] === $value->paths && [] === $value->items) {
            return $value; // a form, or an array with keys
        }
        $root = new Root(Origin::Variable, null, $this->function);
        [$root->variable, $root->stmt, $root->sources, $root->items] = [$variable, $this->statement, $value->paths, $value->items];

        return new Value([] === $value->paths ? [] : [new Path($root)], [] === $value->items ? [] : [new Path($root, [Path::ITEM])], $value->keys);
    }

    /** @param array<string, Value> $variables */
    private function changed(Expr $to, ?Expr $from, array &$variables): Value
    {
        if (null !== $from) {
            $this->value($from, $variables);
        }
        $this->value($to, $variables);
        $this->written($to, null, $variables);

        return new Value();
    }

    /**
     * What an assignment changes.
     *
     * @param array<string, Value> $variables
     */
    private function written(Expr $to, ?Value $value, array &$variables): void
    {
        if ($to instanceof Expr\ArrayDimFetch) {
            if (null !== $to->dim) {
                $this->value($to->dim, $variables);
            }
            if ($to->var instanceof Expr\Variable && \is_string($to->var->name)) {
                $variables[$to->var->name] = Value::union($variables[$to->var->name] ?? new Value(), new Value([], $value->paths ?? []));
            } elseif ($to->var instanceof Expr\PropertyFetch && $to->var->name instanceof Identifier) {
                $property = $to->var->name->toString();
                foreach ($this->entities($this->value($to->var->var, $variables), $to->var->var) as $path) {
                    $this->add(null === $value ? Act::Write : Act::Add, $to, $path, $property, $value);
                }
                $this->keep($to->var, new Value([], $value->paths ?? []), $variables, true);
            }

            return;
        }
        if (($to instanceof Expr\PropertyFetch || $to instanceof Expr\NullsafePropertyFetch) && $to->name instanceof Identifier) {
            $property = $to->name->toString();
            foreach ($this->entities($this->value($to->var, $variables), $to->var) as $path) {
                $this->add(Act::Write, $to, $path, $property, $value);
            }
            $this->keep($to, $value ?? new Value(), $variables);
        }
    }

    /**
     * The properties of a service, inside of a method.
     *
     * @param array<string, Value> $variables
     */
    private function keep(Expr $property, Value $value, array &$variables, bool $isAdded = false): void
    {
        if ($property instanceof Expr\PropertyFetch && $property->var instanceof Expr\Variable && 'this' === $property->var->name && $property->name instanceof Identifier) {
            $key = 'this->'.$property->name->toString();
            $variables[$key] = $isAdded ? Value::union($variables[$key] ?? new Value(), $value) : $value;
        }
    }

    /**
     * The paths that lead to an entity.
     *
     * @return list<Path>
     */
    private function entities(Value $value, Expr $expr): array
    {
        $paths = array_values(array_filter($value->paths, fn (Path $path) => null !== $this->classOf($path)));

        return [] === $paths && [] === $value->paths ? $this->unknown($expr)->paths : $paths;
    }

    private function add(Act $act, Expr $expr, ?Path $path = null, ?string $property = null, ?Value $value = null, ?string $via = null, ?int $flag = null): void
    {
        if (Act::Write === $act && null !== $path && null !== $property && null !== $value && [] === $path->steps) {
            foreach (Origin::Variable === $path->root->origin ? array_column(array_filter($path->root->sources, static fn (Path $source) => [] === $source->steps), 'root') : [$path->root] as $root) {
                $root->assigned[$property] = isset($root->assigned[$property]) ? Value::union($root->assigned[$property], $value) : $value;
            }
        }
        $this->summary->add(new Event($act, $this->statement, $expr, $path, $property, $value, $via, $flag));
    }

    /** @param array<string, Value> $variables */
    private function property(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch, array &$variables): Value
    {
        $object = $this->value($fetch->var, $variables);
        if (!$fetch->name instanceof Identifier) {
            $this->value($fetch->name, $variables);

            return new Value();
        }
        $property = $fetch->name->toString();
        if ($fetch->var instanceof Expr\Variable && 'this' === $fetch->var->name && isset($variables['this->'.$property])) {
            return $variables['this->'.$property];
        }

        $paths = $this->entities($object, $fetch->var);
        if ([] === $paths && $fetch->var instanceof Expr\Variable && 'this' === $fetch->var->name) {
            return $this->ofObject($fetch, $property);
        }

        return $this->relation($property, $fetch, $paths);
    }

    /** What the constructor of an object that is not an entity received: `$this->comment` of an event. */
    private function ofObject(Expr $fetch, string $property): Value
    {
        $class = Access::around($fetch, Stmt\ClassLike::class);
        $constructor = $class?->getMethod('__construct');
        $name = $property;
        foreach (new NodeFinder()->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\PropertyFetch && $assign->var->name instanceof Identifier && $property === $assign->var->name->toString() && $assign->expr instanceof Expr\Variable && \is_string($assign->expr->name)) {
                $name = $assign->expr->name;
            }
        }
        foreach (array_values($constructor->params ?? []) as $i => $param) {
            if ($param->var instanceof Expr\Variable && $name === $param->var->name && null !== $entity = $this->entityOf($param->var, $param->type)) {
                return new Value([new Path(new Root(Origin::Parameter, $entity, strtolower(Access::nameOf($class).'::__construct'), $i))]);
            }
        }

        return new Value();
    }

    /** @param list<Path> $paths */
    private function relation(string $property, Expr $expr, array $paths, ?string $via = null): Value
    {
        $found = $items = [];
        foreach ($paths as $path) {
            $class = $this->classOf($path);
            $metadata = null === $class ? null : $this->project->doctrine->getClassMetadata($class);
            if (null === $metadata || !$metadata->hasAssociation($property)) {
                continue;
            }
            $this->add(Act::Read, $expr, $path, $property, via: $via);
            $next = $path->with($property);
            if ($metadata->isCollectionValuedAssociation($property)) {
                $items[] = $next?->with(Path::ITEM);
            }
            $found[] = $next;
        }

        return new Value(Value::unique($found), Value::unique($items));
    }

    /** @param array<string, Value> $variables */
    private function list(Expr\Array_ $array, array &$variables): Value
    {
        $items = $keys = [];
        foreach ($array->items as $i => $item) {
            if (null !== $item->key) {
                $this->value($item->key, $variables);
            }
            $value = $this->value($item->value, $variables);
            if ($item->unpack) {
                array_push($items, ...$value->items);
            } elseif (null === $item->key) {
                array_push($items, ...$value->paths);
                $keys[(string) $i] = $value;
            } else {
                $key = $item->key instanceof Scalar\String_ ? $item->key->value : $this->project->types->text($item->key);
                null === $key ? array_push($items, ...$value->paths) : $keys[$key] = $value;
            }
        }

        return new Value([], Value::unique($items), array_filter($keys, static fn (Value $value) => !$value->isEmpty()));
    }

    /** @param array<string, Value> $variables */
    private function element(Expr\ArrayDimFetch $fetch, array &$variables): Value
    {
        $list = $this->value($fetch->var, $variables);
        if (null !== $fetch->dim) {
            $this->value($fetch->dim, $variables);
        }
        $key = $fetch->dim instanceof Scalar\String_ || $fetch->dim instanceof Scalar\Int_ ? (string) $fetch->dim->value : null;

        return null !== $key && isset($list->keys[$key]) ? $list->keys[$key] : ($list->isEmpty() ? $this->unknown($fetch, true) : $list->item());
    }

    /** @param array<string, Value> $variables */
    private function created(Expr\New_ $new, array &$variables): Value
    {
        $class = $new->class instanceof Name ? Source::name($new->class) : null;
        if (null !== $load = $this->load($new)) {
            $this->arguments($new->args, $variables);

            return $load;
        }
        if (null === $class) {
            return $this->children($new, $variables);
        }
        if (null !== $collection = $this->collection($new, $class, $variables)) {
            return $collection;
        }
        $isEntity = $this->project->isEntity($class) && class_exists($class);
        $root = new Root(Origin::Created, $isEntity ? $class : null, $this->function, expr: $new);
        $created = $isEntity ? new Value([new Path($root)]) : new Value();
        $key = $this->project->access->declared($class, '__construct');
        if (null === $key) {
            $arguments = $this->arguments($new->args, $variables);

            return $isEntity ? $created : Value::union(...$arguments, ...[new Value()]);
        }
        $this->apply($key, $new, $created, $this->given($key, $new->args, $variables));

        return $created;
    }

    /**
     * `new ArrayCollection([$a, $b])`.
     *
     * @param array<string, Value> $variables
     */
    private function collection(Expr\New_ $new, string $class, array &$variables): ?Value
    {
        if (!is_a($class, Collection::class, true)) {
            return null;
        }

        return ($new->args[0] ?? null) instanceof Arg ? $this->value($new->args[0]->value, $variables) : new Value();
    }

    // Calls

    /**
     * @param array<Node>          $args
     * @param array<string, Value> $variables
     *
     * @return list<Value>
     */
    private function arguments(array $args, array &$variables): array
    {
        $values = [];
        foreach ($args as $arg) {
            if ($arg instanceof Arg) {
                $values[] = $this->value($arg->value, $variables);
            }
        }

        return $values;
    }

    /**
     * The values given to the parameters of a method of the project.
     *
     * @param array<Node>          $args
     * @param array<string, Value> $variables
     *
     * @return list<Value>
     */
    private function given(string $method, array $args, array &$variables): array
    {
        $params = array_values($this->project->methods[$method]->params);
        $values = array_fill(0, \count($params), new Value());
        foreach ($args as $i => $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }
            $value = $this->value($arg->value, $variables);
            $position = null === $arg->name ? $i : (int) array_find_key($params, static fn (Node\Param $param) => $param->var instanceof Expr\Variable && $param->var->name === $arg->name->toString());
            $last = \count($params) - 1;
            if ($position >= $last && 0 <= $last && $params[$last]->variadic) {
                $values[$last] = Value::union($values[$last], new Value([], $arg->unpack ? $value->items : $value->paths));
            } elseif (isset($values[$position])) {
                $values[$position] = $value;
            }
        }

        return array_values($values);
    }

    /** @param array<string, Value> $variables */
    private function applied(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call, ?Value $object, array &$variables): ?Value
    {
        $method = $call->isFirstClassCallable() ? null : $this->project->access->method($call);
        if (null === $method) {
            if ($call instanceof Expr\StaticCall) {
                $this->arguments($call->args, $variables);
            }

            return null;
        }

        return $this->apply($method, $call, $object ?? new Value(), $this->given($method, $call->args, $variables));
    }

    /**
     * What a method of the project does with the entities that it receives.
     *
     * @param list<Value> $arguments
     */
    private function apply(string $method, Expr $call, Value $object, array $arguments, ?string $template = null): Value
    {
        $summary = $this->summary($method);
        $flush = null;
        $created = $this->createdBy($method, $summary, $call);
        foreach ($summary->events as $event) {
            if (Act::Flush === $event->act) {
                if (null === $event->flag || $this->isGiven($method, $call, $event->flag)) {
                    $flush = new Event(Act::Flush, $this->statement, $call, via: $method);
                    $this->summary->add($flush);
                }
                continue;
            }
            foreach (null === $event->path ? [] : $this->seen([$event->path], $method, $object, $arguments, $created) as $path) {
                if ($path->root !== $event->path?->root && $this->isPossible($path, $event)) {
                    $this->add($event->act, $call, $path, $event->property, null === $event->value ? null : $this->seenValue($event->value, $method, $object, $arguments, $created), $template ?? $method);
                }
            }
        }
        $this->summary->calls[] = [$method, $arguments, $flush];

        return $this->seenValue($summary->returned, $method, $object, $arguments, $created);
    }

    /** A voter also reads the relations of the other entities that it knows. */
    private function isPossible(Path $path, Event $event): bool
    {
        $class = $this->classOf($path);

        return Act::Read !== $event->act || (null === $class ? null === $this->rootClass($path->root) : $this->project->doctrine->getClassMetadata($class)->hasAssociation((string) $event->property));
    }

    /**
     * Each call of a method that creates an entity, and returns it, gives another one.
     *
     * @return array<int, Root>
     */
    private function createdBy(string $method, Summary $summary, Expr $call): array
    {
        $created = [];
        foreach ([...$summary->returned->paths, ...$summary->returned->items] as $path) {
            foreach (Origin::Variable === $path->root->origin ? [...$path->root->sources, ...$path->root->items] : [$path] as $source) {
                $root = $source->root;
                if (Origin::Created === $root->origin && $method === $root->function) {
                    $created[spl_object_id($root)] = $this->created[spl_object_id($call).':'.spl_object_id($root)] ??= new Root(Origin::Created, $root->class, $this->function, expr: $call);
                }
            }
        }

        return $created;
    }

    /** Whether a call asks for a flush(), when a parameter decides it. */
    private function isGiven(string $method, Expr $call, int $position): bool
    {
        $param = array_values($this->project->methods[$method]->params)[$position];
        $value = $param->default;
        foreach ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall || $call instanceof Expr\New_ ? $call->args : [] as $i => $arg) {
            if ($arg instanceof Arg && (null === $arg->name ? $i === $position : $param->var instanceof Expr\Variable && $param->var->name === $arg->name->toString())) {
                $value = $arg->value;
            }
        }

        return !$value instanceof Expr\ConstFetch || 'false' !== $value->name->toLowerString();
    }

    /**
     * @param list<Value>      $arguments
     * @param array<int, Root> $created
     */
    private function seenValue(Value $value, string $method, Value $object, array $arguments, array $created): Value
    {
        return new Value(
            $this->seen($value->paths, $method, $object, $arguments, $created),
            $this->seen($value->items, $method, $object, $arguments, $created),
            array_map(fn (Value $item) => $this->seenValue($item, $method, $object, $arguments, $created), $value->keys),
        );
    }

    /**
     * The paths of a method, from the ones of its caller.
     *
     * @param list<Path>       $paths
     * @param list<Value>      $arguments
     * @param array<int, Root> $created   the entities of this call, by the root of the method
     *
     * @return list<Path>
     */
    private function seen(array $paths, string $method, Value $object, array $arguments, array $created, int $depth = 0): array
    {
        $seen = [];
        foreach ($paths as $path) {
            $root = $path->root;
            if ($root->function === $method && Origin::Variable === $root->origin && 4 > $depth) {
                [$sources, $steps] = Path::ITEM === ($path->steps[0] ?? null) ? [$root->items, \array_slice($path->steps, 1)] : [$root->sources, $path->steps];
                foreach ($this->seen($sources, $method, $object, $arguments, $created, $depth + 1) as $source) {
                    $seen[] = $source->with($steps);
                }
                continue;
            }
            if (isset($created[spl_object_id($root)])) {
                $seen[] = new Path($created[spl_object_id($root)], $path->steps);
                continue;
            }
            $given = $root->function !== $method ? null : match ($root->origin) {
                Origin::This => $object,
                Origin::Parameter => $arguments[$root->position ?? 0] ?? new Value(),
                default => null,
            };
            if (null === $given) {
                $seen[] = $path;
                continue;
            }
            $isItem = Path::ITEM === ($path->steps[0] ?? null);
            foreach ($isItem ? $given->item()->paths : $given->paths as $source) {
                $seen[] = $source->with($isItem ? \array_slice($path->steps, 1) : $path->steps);
            }
        }

        return Value::unique($seen);
    }

    /** @param array<string, Value> $variables */
    private function called(Expr\MethodCall|Expr\NullsafeMethodCall $call, array &$variables): Value
    {
        $name = $call->name instanceof Identifier ? strtolower($call->name->toString()) : '';
        if ($this->project->types->is($call->var, ObjectManager::class)) {
            $value = $this->managed($call, $name, $variables);
            if (null !== $value) {
                return $value;
            }
        }
        $load = $this->load($call);
        if (null !== $load) {
            $this->value($call->var, $variables);
            $this->arguments($call->args, $variables);

            return $load;
        }
        $object = $this->value($call->var, $variables);
        if (null !== $applied = $this->applied($call, $object, $variables)) {
            return $applied->isEmpty() ? $this->unknown($call) : $applied;
        }
        if ($this->isList($call->var, $object)) {
            return $this->onCollection($call, $name, $object, $variables);
        }

        return $this->framework($call, $name, $object, $variables);
    }

    /** Not a service that the method receives. */
    private function isList(Expr $expr, Value $value): bool
    {
        $classes = $this->project->types->classes($expr);

        return $this->project->types->is($expr, Collection::class)
            || ([] !== $value->items && ([] === $classes || (!$this->isForm($expr) && array_any($classes, static fn (string $class) => is_a($class, \Traversable::class, true)))));
    }

    /** The entities that a query, or a finder, loads. */
    private function load(Expr $call): ?Value
    {
        $load = $this->project->plan($this->function)->loads[$call] ?? null;
        if (null === $load) {
            return null;
        }
        [$entity, $isList] = $load;
        $path = new Path(new Root(Origin::Loaded, $entity, $this->function, expr: $call));

        return $isList ? new Value([], [$path]) : new Value([$path]);
    }

    /** @param array<string, Value> $variables */
    private function managed(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name, array &$variables): ?Value
    {
        $first = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
        if ('flush' === $name) {
            $this->add(Act::Flush, $call, flag: $this->flag());

            return new Value();
        }
        if (null !== $first && ('persist' === $name || 'remove' === $name)) {
            foreach ($this->entities($this->value($first, $variables), $first) as $path) {
                $this->add('persist' === $name ? Act::Persist : Act::Remove, $call, $path);
            }

            return new Value();
        }
        if ('getreference' === $name && null !== $first && null !== $entity = Access::className($first)) {
            $this->arguments(\array_slice($call->args, 1), $variables);

            return new Value([new Path(new Root(Origin::Loaded, $entity, $this->function, expr: $call))]);
        }
        if (null !== $first && \in_array($name, ['wrapintransaction', 'transactional'], true) && ($first instanceof Expr\Closure || $first instanceof Expr\ArrowFunction)) {
            $value = $this->closure($first, [], $variables);
            $this->add(Act::Flush, $call);

            return $value;
        }

        return null;
    }

    /** The parameter that decides whether the statement runs: `if ($flush) { $this->em->flush(); }`. */
    private function flag(): ?int
    {
        $if = $this->statement->getAttribute('parent');
        if (!$if instanceof Stmt\If_ || !$if->cond instanceof Expr\Variable) {
            return null;
        }
        $position = array_find_key(array_values($this->project->methods[$this->function]->params), static fn (Node\Param $param) => $param->var instanceof Expr\Variable && $param->var->name === $if->cond->name);

        return \is_int($position) ? $position : null;
    }

    /** @param array<string, Value> $variables */
    private function onCollection(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name, Value $collection, array &$variables): Value
    {
        $closure = array_find($call->args, static fn (Node $arg) => $arg instanceof Arg && self::isCallable($arg->value));
        $returned = new Value();
        $given = new Value();
        foreach ($call->args as $arg) {
            if ($arg === $closure) {
                // the key comes first in exists(), forAll() and findFirst(), the accumulator in reduce()
                $item = $collection->item();
                $returned = $this->callable($arg->value, \in_array($name, ['exists', 'forall', 'findfirst', 'reduce', 'partition'], true) ? [new Value(), $item] : [$item], $variables);
            } elseif ($arg instanceof Arg) {
                $given = $this->value($arg->value, $variables);
            }
        }
        $act = match ($name) {
            'add', 'set', 'offsetset' => Act::Add,
            'remove', 'removeelement', 'offsetunset' => Act::Take,
            'clear' => Act::Write,
            default => null,
        };
        if (null !== $act) {
            foreach ($collection->paths as $path) {
                $property = array_last($path->steps);
                if (null !== $property && Path::ITEM !== $property) {
                    $this->add($act, $call, new Path($path->root, \array_slice($path->steps, 0, -1)), $property, $given);
                }
            }
            if (Act::Add === $act && $call->var instanceof Expr\Variable && \is_string($call->var->name)) {
                $variables[$call->var->name] = Value::union($collection, new Value([], $given->paths));
            }

            return new Value();
        }

        return match (true) {
            'map' === $name => new Value([], [...$returned->paths, ...$returned->items]),
            \in_array($name, self::SOME, true) => new Value([], $collection->items, $collection->keys),
            \in_array($name, self::ONE, true) => $collection->item(),
            default => new Value(),
        };
    }

    /**
     * The code outside of the project that is known to change an entity, or to read it.
     *
     * @param array<string, Value> $variables
     */
    private function framework(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name, Value $object, array &$variables): Value
    {
        $given = $this->arguments($call->args, $variables);
        $data = $object->keys['data'] ?? null;
        if (\in_array($name, ['createform', 'create', 'createbuilder', 'createformbuilder', 'createnamed'], true) && $this->isForm($call)) {
            $position = array_find_key($given, static fn (Value $value) => [] !== $value->paths);

            return new Value([], [], ['data' => null === $position ? new Value() : $given[$position], 'type' => new Value()]);
        }
        if (null !== $data) {
            if ('getdata' === $name) {
                return $data->isEmpty() ? $this->unknown($call) : $data;
            }
            if ('handlerequest' === $name || 'submit' === $name) {
                foreach ($data->paths as $path) {
                    $this->add(Act::Write, $call, $path, Path::ANY);
                }
            }

            return $this->isForm($call) ? $object : new Value();
        }
        $changed = match ($name) {
            'setvalue' => $this->project->types->is($call->var, 'Symfony\Component\PropertyAccess\PropertyAccessorInterface') ? $given[0] ?? null : null,
            'deserialize', 'denormalize' => $given[3]->keys['object_to_populate'] ?? null,
            default => null,
        };
        foreach ($changed->paths ?? [] as $path) {
            $this->add(Act::Write, $call, $path, Path::ANY);
        }
        if (null !== $changed) {
            return $changed;
        }
        if (\in_array($name, ['render', 'renderview', 'renderblock', 'renderblockview', 'renderform', 'display', 'context', 'stream'], true)) {
            $this->render($call, Value::union(new Value(), ...$given)->keys);
        } elseif (\in_array($name, ['isgranted', 'denyaccessunlessgranted'], true)) {
            $this->granted($call, $given[1] ?? new Value());
        } elseif (\in_array($name, ['json', 'serialize', 'normalize'], true)) {
            $this->serialized($call, $given);
        }

        return $this->unknown($call);
    }

    /**
     * @param array<string, Value> $context
     */
    private function render(Expr\MethodCall|Expr\NullsafeMethodCall $call, array $context): void
    {
        $names = null;
        foreach ($call->args as $arg) {
            $names ??= $arg instanceof Arg ? $this->template($arg->value) : null;
        }
        if (null === $names) {
            // the template is given by another call, such as htmlTemplate() of an email
            $texts = new NodeFinder()->findInstanceOf($this->project->methods[$this->function]->stmts ?? [], Scalar\String_::class);
            $names = array_values(array_filter(array_column($texts, 'value'), static fn (string $text) => str_ends_with($text, '.twig')));
        }
        $this->within($call, fn () => $this->project->templates?->render($names, $context));
    }

    /** @return list<string>|null the names of the templates that an expression gives, with a star for what the code decides */
    private function template(Expr $expr): ?array
    {
        if ($expr instanceof Expr\Ternary || $expr instanceof Expr\Match_) {
            $choices = $expr instanceof Expr\Ternary ? [$expr->if ?? $expr->cond, $expr->else] : array_map(static fn (Node\MatchArm $arm) => $arm->body, array_values($expr->arms));

            return array_merge(...array_map(fn (Expr $choice) => $this->template($choice) ?? [], $choices)) ?: null;
        }
        $parts = match (true) {
            $expr instanceof Expr\BinaryOp\Concat => [...$this->template($expr->left) ?? ['*'], ...$this->template($expr->right) ?? ['*']],
            $expr instanceof Scalar\InterpolatedString => array_map(static fn (Node $part) => $part instanceof Node\InterpolatedStringPart ? $part->value : '*', $expr->parts),
            $expr instanceof Scalar\String_ => [$expr->value],
            default => [$this->project->types->text($expr) ?? '*'],
        };
        $name = implode('', $parts);
        $isPart = $expr->getAttribute('parent') instanceof Expr\BinaryOp\Concat;

        return $isPart || str_ends_with($name, '.twig') ? [$name] : null;
    }

    /** Reads the voters that decide on an entity. */
    public function granted(?Expr $call, Value $subject): void
    {
        $call ??= $this->renderer ?? throw new \LogicException('A template is rendered by some code');
        if ([] === $subject->paths) {
            return;
        }
        $class = $this->classOf($subject->paths[0]);
        foreach ($this->project->classes as $name => $voter) {
            $method = $name.'::voteonattribute';
            if (!isset($this->project->methods[$method])) {
                continue;
            }
            $entities = array_filter(array_map(static fn (Expr\Instanceof_ $test) => $test->class instanceof Name ? Source::name($test->class) : '', new NodeFinder()->findInstanceOf([$voter], Expr\Instanceof_::class)), $this->project->isEntity(...));
            if (null === $class || [] === $entities || array_any($entities, static fn (string $entity) => is_a($class, $entity, true))) {
                $this->apply($method, $call, new Value(), [new Value(), $subject, new Value(), new Value()]);
            }
        }
    }

    /** The template of an action that returns its variables: `#[Template('blog/index.html.twig')]`. */
    private function rendered(Stmt\ClassMethod|Stmt\Function_ $function): void
    {
        foreach (array_merge(...array_map(static fn (Node\AttributeGroup $group) => $group->attrs, $function->attrGroups)) as $attribute) {
            $name = 'Template' === $attribute->name->getLast() && isset($attribute->args[0]) ? $this->template($attribute->args[0]->value) : null;
            $stmt = array_last($function->stmts ?? []);
            if (null !== $name && null !== $stmt) {
                $this->statement = $stmt;
                $this->within($attribute->args[0]->value, fn () => $this->project->templates?->render($name, $this->summary->returned->keys));
            }
        }
    }

    /** The code that renders the template being read. */
    private ?Expr $renderer = null;

    private function within(Expr $renderer, \Closure $read): void
    {
        [$outer, $this->renderer] = [$this->renderer, $renderer];
        $read();
        $this->renderer = $outer;
    }

    /** Reads what no method of the project renders. */
    public function from(string $name, Stmt $stmt, \Closure $read): void
    {
        [$this->summary, $this->function, $this->statement] = [$this->summaries['template of '.$name] = new Summary(), 'template of '.$name, $stmt];
        $this->within(new Expr\Variable('this'), $read);
    }

    /** `article.author` in a template: the method that Twig calls, or the property. */
    public function attribute(Value $object, string $name, string $template): Value
    {
        $expr = $this->renderer ?? throw new \LogicException('A template is rendered by some code');
        $found = [new Value()];
        foreach ($object->paths as $path) {
            $class = $this->classOf($path);
            if (null === $class) {
                continue;
            }
            $method = array_find([$name, 'get'.$name, 'is'.$name, 'has'.$name], static fn (string $method) => method_exists($class, $method));
            $key = null === $method ? null : $this->project->access->declared($class, $method);
            if (null !== $key) {
                $found[] = $this->apply($key, $expr, new Value([$path]), array_fill(0, \count($this->project->methods[$key]->params), new Value()), $template);
            } else {
                $found[] = $this->relation($name, $expr, [$path], $template);
            }
        }

        return Value::union(...$found);
    }

    /** `this.posts` in the template of a component. */
    public function attributeOf(string $class, string $name, string $template): Value
    {
        $expr = $this->renderer ?? throw new \LogicException('A template is rendered by some code');
        foreach ([$name, 'get'.$name, 'is'.$name, 'has'.$name] as $method) {
            if (null !== $key = $this->project->access->declared($class, $method)) {
                return $this->apply($key, $expr, new Value(), array_fill(0, \count($this->project->methods[$key]->params), new Value()), $template);
            }
        }

        return new Value();
    }

    /**
     * `render(controller('App\Controller\BlogController::form', {post: post}))` in a template.
     *
     * @param array<string, Value> $arguments by name
     */
    public function invoke(string $controller, array $arguments): void
    {
        $key = $this->project->access->declared(...explode('::', ltrim($controller, '\\'), 2));
        if (null !== $key && null !== $this->renderer) {
            $given = array_map(static fn (Node\Param $param) => $param->var instanceof Expr\Variable && \is_string($param->var->name) ? $arguments[$param->var->name] ?? new Value() : new Value(), array_values($this->project->methods[$key]->params));
            $this->apply($key, $this->renderer, new Value(), $given);
        }
    }

    /**
     * The relations that the serializer reads.
     *
     * @param list<Value> $given
     */
    private function serialized(Expr $call, array $given): void
    {
        $groups = [];
        foreach (new NodeFinder()->findInstanceOf([$call], Node\ArrayItem::class) as $item) {
            if (null !== $item->key && 'groups' === $this->project->types->text($item->key)) {
                foreach ($item->value instanceof Expr\Array_ ? array_column($item->value->items, 'value') : [$item->value] as $group) {
                    $groups[] = (string) $this->project->types->text($group);
                }
            }
        }
        $value = $given[0] ?? new Value();
        $values = [...array_values($value->keys), $value];
        foreach ($values as $one) {
            foreach ([...$one->paths, ...$one->items] as $path) {
                $this->grouped($path, $groups, $call);
            }
        }
    }

    /** @param list<string> $groups */
    private function grouped(Path $path, array $groups, Expr $call, int $depth = 0): void
    {
        $class = $this->classOf($path);
        foreach (null === $class || 4 < $depth ? [] : $this->project->doctrine->getClassMetadata($class)->getAssociationNames() as $relation) {
            if (null === $class) {
                continue;
            }
            $members = [new \ReflectionProperty($class, $relation), ...array_map(static fn (string $name) => new \ReflectionMethod($class, $name), array_filter(['get'.$relation, $relation], static fn (string $name) => method_exists($class, $name)))];
            $of = [];
            foreach ($members as $member) {
                foreach ($member->getAttributes() as $attribute) {
                    if (str_starts_with($attribute->getName(), 'Symfony\Component\Serializer\\') && str_ends_with($attribute->getName(), '\Groups')) {
                        $names = array_values($attribute->getArguments())[0] ?? [];
                        array_push($of, ...array_filter(\is_array($names) ? $names : [$names], is_string(...)));
                    }
                }
            }
            if ([] === $groups && 0 === $depth) {
                $this->add(Act::Read, $call, $path, $relation, via: 'the serializer, which reads every relation without groups');
            } elseif ([] !== array_intersect([...$groups, ...\in_array('*', $groups, true) ? $of : []], $of)) {
                $value = $this->relation($relation, $call, [$path]);
                foreach ([] === $value->items ? $value->paths : $value->items as $next) {
                    $this->grouped($next, $groups, $call, $depth + 1);
                }
            }
        }
    }

    private function isForm(Expr $expr): bool
    {
        return $this->project->types->is($expr, 'Symfony\Component\Form\FormInterface', 'Symfony\Component\Form\FormBuilderInterface');
    }

    /** @param array<string, Value> $variables */
    private function function(Expr\FuncCall $call, array &$variables): Value
    {
        $name = $call->name instanceof Name ? strtolower($call->name->getLast()) : '';
        $values = [];
        $closure = null;
        foreach ($call->args as $arg) {
            if ($arg instanceof Arg && self::isCallable($arg->value)) {
                $closure = $arg->value;
            } elseif ($arg instanceof Arg) {
                $values[] = $this->value($arg->value, $variables);
            }
        }
        $all = Value::union(...$values, ...[new Value()]);
        $returned = new Value();
        if (null !== $closure) {
            $item = new Value($all->item()->paths);
            $returned = $this->callable($closure, 'array_reduce' === $name ? [new Value(), $item] : [$item, $item, $item], $variables);
        }

        return match (true) {
            'array_map' === $name => null === $closure ? $this->unknown($call) : new Value([], [...$returned->paths, ...$returned->items]),
            \in_array($name, self::SAME_ITEMS, true) => new Value([], $all->item()->paths),
            \in_array($name, self::ONE_ITEM, true) => $all->item(),
            default => $this->unknown($call),
        };
    }

    private static function isCallable(Expr $expr): bool
    {
        return $expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction || (($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) && $expr->isFirstClassCallable());
    }

    /**
     * @param list<Value>          $given
     * @param array<string, Value> $variables
     */
    private function callable(Expr $callable, array $given, array &$variables): Value
    {
        if ($callable instanceof Expr\Closure || $callable instanceof Expr\ArrowFunction) {
            return $this->closure($callable, $given, $variables);
        }
        $method = $callable instanceof Expr\MethodCall || $callable instanceof Expr\StaticCall ? $this->project->access->method($callable) : null;
        if (null === $method) {
            return new Value();
        }
        $given = \array_slice([...$given, ...array_fill(0, \count($this->project->methods[$method]->params), new Value())], 0, \count($this->project->methods[$method]->params));

        return $this->apply($method, $callable, $callable instanceof Expr\MethodCall ? $this->value($callable->var, $variables) : new Value(), $given);
    }

    /**
     * @param list<Value>          $given     the arguments that are known
     * @param array<string, Value> $variables
     */
    private function closure(Expr\Closure|Expr\ArrowFunction $closure, array $given, array $variables): Value
    {
        $own = $variables;
        foreach (array_values($closure->params) as $i => $param) {
            if (!$param->var instanceof Expr\Variable || !\is_string($param->var->name)) {
                continue;
            }
            $value = $given[$i] ?? new Value();
            if ($value->isEmpty() && null !== $entity = $this->entityOf($param->var, $param->type)) {
                $value = new Value([new Path(new Root(Origin::Unknown, $entity, $this->function))]);
            }
            $own[$param->var->name] = $value->isEmpty() ? $value : $this->named($param->var->name, $value);
        }
        if ($closure instanceof Expr\ArrowFunction) {
            return $this->value($closure->expr, $own);
        }
        // what a closure returns is not what the function returns
        $returned = $this->summary->returned;
        $this->summary->returned = new Value();
        $this->block($closure->stmts, $own);
        [$value, $this->summary->returned] = [$this->summary->returned, $returned];

        return $value;
    }
}
