<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\Common\Collections\ReadableCollection;
use Doctrine\ORM\Mapping\MappingAttribute;
use Doctrine\ORM\Mapping\ToManyAssociationMapping;
use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Replaces the collections of Doctrine by arrays.
 *
 * @internal
 */
final class Collections
{
    /** The methods whose closure receives the key first. */
    private const array SEARCHES = ['exists' => 'array_any', 'forall' => 'array_all', 'findfirst' => 'array_find'];
    private const array CHANGES = ['add', 'set', 'clear', 'remove', 'removeelement'];

    private NodeFinder $finder;
    private Plan $plan;
    private readonly Comparisons $comparisons;
    /** @var array<string, true>|null the properties and the variables whose elements have keys that the code chooses */
    private ?array $keyed = null;

    /** @param list<Plan> $plans what is already converted */
    public function __construct(private readonly Project $project, private readonly array $plans, Flow $flow)
    {
        $this->finder = new NodeFinder();
        $this->comparisons = new Comparisons($project, $flow);
    }

    public function plan(Source $source): Plan
    {
        $this->plan = new Plan();
        foreach ($this->finder->findInstanceOf($source->stmts, Expr::class) as $expr) {
            $stmt = Access::around($expr, Stmt::class);
            if (null !== $stmt && array_any($this->plans, static fn (Plan $plan) => [] === ($plan->replaced[$stmt] ?? null))) {
                continue;
            }
            try {
                $this->convert($expr);
            } catch (NotConvertible $e) {
                $this->plan->failures[] = [$this->statement($expr), $e->getMessage()];
            }
        }

        return $this->plan;
    }

    private function isCollection(?Node $node): bool
    {
        return match (true) {
            $node instanceof Name => is_a(Source::name($node), ReadableCollection::class, true),
            $node instanceof Expr => $this->project->types->is($node, ReadableCollection::class),
            default => false,
        };
    }

    private function convert(Expr $expr): void
    {
        if ($expr instanceof Expr\New_ && $this->isCollection($expr->class)) {
            $this->replace($expr, ($expr->args[0] ?? null) instanceof Arg ? $expr->args[0]->value : self::array());
        } elseif ($expr instanceof Expr\Instanceof_ && $this->isCollection($expr->class)) {
            $this->replace($expr, self::call('is_array', $expr->expr));
        } elseif (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $expr->name instanceof Identifier && $this->isCollection($expr->var)) {
            $name = strtolower($expr->name->toString());
            if (\in_array($name, self::CHANGES, true)) {
                $this->change($expr, $name);
            } elseif ('isempty' === $name || 'first' === $name || 'last' === $name) {
                $this->end($expr, $name);
            } else {
                $this->replace($expr, $this->converted($expr, $name) ?? throw new NotConvertible("the collections are arrays now, without {$expr->name->toString()}()"));
            }
        }
    }

    private function converted(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name): ?Expr
    {
        $list = $call instanceof Expr\NullsafeMethodCall ? new Expr\BinaryOp\Coalesce($call->var, self::array()) : $call->var;
        $args = array_values(array_filter($call->args, static fn (Node $arg) => $arg instanceof Arg));
        $first = ($args[0] ?? null)?->value;

        return match (true) {
            isset(self::SEARCHES[$name]) => self::call(self::SEARCHES[$name], $list, $this->swapped($first)),
            'toarray' === $name => $list,
            'getvalues' === $name => $this->isStored($call->var) ? $list : self::call('array_values', $list),
            'getkeys' === $name => self::call('array_keys', $list),
            'count' === $name => self::call('count', $list),
            'getiterator' === $name => new Expr\New_(new Name\FullyQualified(\ArrayIterator::class), [new Arg($list)]),
            null === $first => null,
            'contains' === $name => $this->comparisons->contains($list, $first) ?? self::call('in_array', $first, $list, new Expr\ConstFetch(new Name('true'))),
            'indexof' === $name => self::call('array_search', $first, $list, new Expr\ConstFetch(new Name('true'))),
            'containskey' === $name => self::call('array_key_exists', $first, $list),
            'get' === $name => new Expr\BinaryOp\Coalesce(new Expr\ArrayDimFetch($list, $first), new Expr\ConstFetch(new Name('null'))),
            'map' === $name => self::call('array_map', $first, $list),
            'filter' === $name => self::call('array_filter', $list, $first),
            'reduce' === $name => self::call('array_reduce', $list, $first, ...array_map(static fn (Arg $arg) => $arg->value, \array_slice($args, 1))),
            'slice' === $name => self::call('array_slice', $list, $first, ($args[1] ?? null)->value ?? new Expr\ConstFetch(new Name('null')), new Expr\ConstFetch(new Name('true'))),
            default => null,
        };
    }

    /** Whether the elements have the keys of a list: a relation, or the getter of one. */
    private function isStored(Expr $list): bool
    {
        if ($list instanceof Expr\PropertyFetch && $list->name instanceof Identifier) {
            $class = $list->var instanceof Expr\Variable && 'this' === $list->var->name ? (string) Access::nameOf(Access::around($list, Stmt\ClassLike::class)) : $this->project->types->classes($list->var)[0] ?? '';

            return class_exists($class) && $this->project->isEntity($class) && $this->project->doctrine->getClassMetadata($class)->hasAssociation($list->name->toString()) && !$this->isKeyed($list);
        }
        if (!$list instanceof Expr\MethodCall || !$list->name instanceof Identifier) {
            return false;
        }
        if ($this->isCollection($list->var)) {
            return 'map' === $list->name->toLowerString() && $this->isStored($list->var);
        }
        $getter = $this->project->methods[$this->project->access->method($list) ?? '']->stmts ?? [];

        return 1 === \count($getter) && $getter[0] instanceof Stmt\Return_ && $getter[0]->expr instanceof Expr\PropertyFetch && $this->isStored($getter[0]->expr);
    }

    /** isEmpty(), first() and last(), whose code depends on what is around: `$comments->first() ?: null`. */
    private function end(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name): void
    {
        $parent = $call->getAttribute('parent');
        $list = $call instanceof Expr\NullsafeMethodCall ? new Expr\BinaryOp\Coalesce($call->var, self::array()) : $call->var;
        if ('isempty' === $name) {
            if ($parent instanceof Expr\BooleanNot) {
                $this->replace($parent, new Expr\BinaryOp\NotIdentical(self::array(), $list));
            } else {
                $this->replace($call, new Expr\BinaryOp\Identical(self::array(), $list));
            }

            return;
        }
        $read = self::call('first' === $name ? 'array_first' : 'array_last', $list);
        if ($parent instanceof Expr\Ternary && null === $parent->if && $parent->cond === $call && $parent->else instanceof Expr\ConstFetch && 'null' === $parent->else->name->toLowerString()) {
            $this->replace($parent, $read);
        } else {
            $this->replace($call, new Expr\BinaryOp\Coalesce($read, new Expr\ConstFetch(new Name('false'))));
        }
    }

    /** The closure of exists(), forAll() or findFirst(), which receives the key first. */
    private function swapped(?Expr $closure): Expr
    {
        if (!$closure instanceof Expr\Closure && !$closure instanceof Expr\ArrowFunction) {
            throw new NotConvertible('the closure receives the element first, then its key');
        }
        $swapped = $closure instanceof Expr\ArrowFunction ? clone $closure : clone $closure;
        $key = $closure->params[0] ?? null;
        $item = $closure->params[1] ?? new Param(new Expr\Variable('item'));
        $name = null !== $key && $key->var instanceof Expr\Variable ? $key->var->name : null;
        $isKeyRead = null !== $key && null !== $name && null !== $this->finder->findFirst($closure instanceof Expr\Closure ? $closure->stmts : [$closure->expr], static fn (Node $node) => $node instanceof Expr\Variable && $node->name === $name);
        $swapped->params = $isKeyRead ? [$item, $key] : [$item];

        return $swapped;
    }

    /** What changes a collection: the array takes a new value. */
    private function change(Expr\MethodCall|Expr\NullsafeMethodCall $call, string $name): void
    {
        $list = $this->variable($call->var);
        $argument = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
        $value = ($call->args[1] ?? null) instanceof Arg ? $call->args[1]->value : null;
        $stmt = $this->statement($call);
        $isStatement = $stmt instanceof Stmt\Expression && $stmt->expr === $call;
        if ('removeelement' === $name && null !== $argument) {
            $new = [new Stmt\Expression(new Expr\Assign($list, $this->without($list, $argument)))];
            if ($isStatement) {
                $this->rewrite($stmt, $new);
            } else {
                $this->removedIf($call, $stmt, $argument, $new);
            }

            return;
        }
        if (!$isStatement) {
            throw new NotConvertible('the collections are arrays now: change it in a statement of its own');
        }
        $this->rewrite($stmt, match (true) {
            'clear' === $name => [new Stmt\Expression(new Expr\Assign($list, self::array()))],
            'add' === $name && null !== $argument => [new Stmt\Expression(new Expr\Assign(new Expr\ArrayDimFetch($list), $argument))],
            'set' === $name && null !== $argument && null !== $value => [new Stmt\Expression(new Expr\Assign(new Expr\ArrayDimFetch($list, $argument), $value))],
            'remove' === $name && null !== $argument => [new Stmt\Unset_([new Expr\ArrayDimFetch($list, $argument)])],
            default => throw new NotConvertible('the collections are arrays now'),
        });
    }

    private function without(Expr $list, Expr $element): Expr
    {
        $isSimple = $element instanceof Expr\Variable || ($element instanceof Expr\PropertyFetch && $element->var instanceof Expr\Variable);
        if (!$isSimple) {
            throw new NotConvertible('the collections are arrays now: put the element to remove in a variable');
        }
        $others = $this->comparisons->others(Context::copy($element));
        if (null !== $others) {
            return $this->listed($list, self::call('array_filter', Context::copy($list), $others));
        }
        $classes = $this->project->types->classes($element);
        $type = 1 === \count($classes) && class_exists($classes[0]) ? new Name\FullyQualified($classes[0]) : null;
        $item = new Expr\ArrowFunction(['static' => !$element instanceof Expr\PropertyFetch, 'params' => [new Param(new Expr\Variable('item'), type: $type)], 'expr' => new Expr\BinaryOp\NotIdentical(new Expr\Variable('item'), Context::copy($element))]);

        return $this->listed($list, self::call('array_filter', Context::copy($list), $item));
    }

    /** What is left of a list, with the keys of a list unless the code uses its own. */
    private function listed(Expr $list, Expr $left): Expr
    {
        return $this->isKeyed($list) ? $left : self::call('array_values', $left);
    }

    /** Whether remove(), set() or `indexBy` give keys to a property or to a variable. */
    private function isKeyed(Expr $list): bool
    {
        if (null === $this->keyed) {
            $this->keyed = [];
            foreach ($this->project->sources as $source) {
                foreach ($this->finder->findInstanceOf($source->stmts, Expr\MethodCall::class) as $call) {
                    if ($call->name instanceof Identifier && \in_array($call->name->toLowerString(), ['remove', 'set'], true) && $this->isCollection($call->var)) {
                        $this->keyed[self::name($call->var)] = true;
                    }
                }
            }
            foreach ($this->project->entities() as $entity) {
                foreach ($this->project->doctrine->getClassMetadata($entity)->associationMappings as $name => $mapping) {
                    if ($mapping instanceof ToManyAssociationMapping && $mapping->isIndexed()) {
                        $this->keyed["->$name"] = true;
                    }
                }
            }
        }

        return isset($this->keyed[self::name($list)]);
    }

    private static function name(Expr $list): string
    {
        return match (true) {
            $list instanceof Expr\Variable && \is_string($list->name) => '$'.$list->name,
            ($list instanceof Expr\PropertyFetch || $list instanceof Expr\NullsafePropertyFetch) && $list->name instanceof Identifier => '->'.$list->name->toString(),
            default => '',
        };
    }

    /**
     * `if ($this->comments->removeElement($comment)) { ... }`.
     *
     * @param list<Stmt> $removal
     */
    private function removedIf(Expr $call, Stmt $stmt, Expr $element, array $removal): void
    {
        $parent = $call->getAttribute('parent');
        $isNot = $parent instanceof Expr\BooleanNot;
        $condition = $isNot ? $parent : $call;
        if (!$stmt instanceof Stmt\If_ || $stmt->cond !== $condition || [] !== $stmt->elseifs || null !== $stmt->else || [] === $stmt->stmts || !($call instanceof Expr\MethodCall)) {
            throw new NotConvertible('the collections are arrays now: remove the element in a statement of its own');
        }
        $this->plan->replaced[$call] = $this->comparisons->contains($call->var, $element) ?? self::call('in_array', $element, $call->var, new Expr\ConstFetch(new Name('true')));
        $this->changed($stmt);
        if ($isNot) {
            $this->plan->after[$stmt] = $removal;
        } else {
            $this->plan->before[$stmt->stmts[0]] = $removal;
        }
    }

    /** An array is a copy: only a property, or a variable that the function created, can change. */
    private function variable(Expr $list): Expr
    {
        if ($list instanceof Expr\PropertyFetch) {
            return $list;
        }
        if ($list instanceof Expr\Variable) {
            $function = Access::around($list, Node\FunctionLike::class);
            $assigns = $this->finder->findInstanceOf($function?->getStmts() ?? [], Expr\Assign::class);
            if (array_any($assigns, fn (Expr\Assign $assign) => $assign->var instanceof Expr\Variable && $assign->var->name === $list->name && $assign->expr instanceof Expr\New_ && $this->isCollection($assign->expr->class))) {
                return $list;
            }
        }

        throw new NotConvertible('the collections are arrays now, and this one is a copy: change the property of the entity, in a method of the entity');
    }

    private function statement(Expr $expr): Stmt
    {
        return Access::around($expr, Stmt::class) ?? throw new \LogicException('An expression is in a statement');
    }

    private function replace(Expr $expr, Expr $by): void
    {
        $this->plan->replaced[$expr] = $by;
        $this->changed($this->statement($expr));
    }

    /** @param list<Stmt> $by */
    private function rewrite(Stmt $stmt, array $by): void
    {
        $this->plan->replaced[$stmt] = $by;
        $this->changed($stmt);
    }

    /** The entities keep no original code. */
    private function changed(Stmt $stmt): void
    {
        $class = Access::nameOf(Access::around($stmt, Stmt\ClassLike::class));
        if (!$stmt instanceof Stmt\Property && !$stmt instanceof Stmt\ClassMethod && (null === $class || !$this->project->isEntity($class))) {
            $this->plan->changes[] = [[$stmt], []];
        }
    }

    private static function array(): Expr\Array_
    {
        return new Expr\Array_([], ['kind' => Expr\Array_::KIND_SHORT]);
    }

    private static function call(string $function, Expr ...$arguments): Expr\FuncCall
    {
        return new Expr\FuncCall(new Name($function), array_map(static fn (Expr $argument) => new Arg($argument), array_values($arguments)));
    }

    /** Changes the types of the declarations, once the expressions are converted. */
    public function types(Source $source): void
    {
        $nodes = $this->finder->find($source->stmts, static fn (Node $node) => $node instanceof Param || $node instanceof Stmt\Property || $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction);
        foreach ($nodes as $node) {
            // the rule for the entities reads the properties of the relations
            if (($node instanceof Param || $node instanceof Stmt\Property) && array_any($node->attrGroups, static fn (Node\AttributeGroup $group) => array_any($group->attrs, static fn (Node\Attribute $attribute) => is_a(Source::name($attribute->name), MappingAttribute::class, true)))) {
                continue;
            }
            if ($node instanceof Param || $node instanceof Stmt\Property) {
                $type = $this->typed($node->type);
                $isChanged = $type !== $node->type;
                $node->type = $type;
            } elseif ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                $type = $this->typed($node->returnType);
                $isChanged = $type !== $node->returnType;
                $node->returnType = $type;
            } else {
                continue;
            }
            $doc = $node->getDocComment();
            $text = null === $doc ? '' : self::documented($doc->getText());
            if (null !== $doc && $text !== $doc->getText() && !str_contains($text, Source::ORIGINAL)) {
                $node->setDocComment(new Doc($text));
                $isChanged = true;
            }
            $source->isChanged = $source->isChanged || $isChanged;
        }
    }

    /**
     * @param Identifier|Name|Node\ComplexType|null $type
     *
     * @return Identifier|Name|Node\ComplexType|null
     */
    private function typed(?Node $type): ?Node
    {
        if ($type instanceof Name && $this->isCollection($type)) {
            return new Identifier('array');
        }
        if ($type instanceof Node\NullableType && $this->isCollection($type->type)) {
            return new Node\NullableType(new Identifier('array'));
        }
        if ($type instanceof Node\UnionType && array_any($type->types, $this->isCollection(...))) {
            $types = array_values(array_filter($type->types, fn (Node $one) => !$this->isCollection($one) && !($one instanceof Identifier && 'array' === $one->toLowerString())));

            return [] === $types ? new Identifier('array') : new Node\UnionType([new Identifier('array'), ...$types]);
        }

        return $type;
    }

    /** The types of a docblock. */
    public static function documented(string $doc): string
    {
        $collection = '\\\\?(?:\w+\\\\)*(?:Array|Persistent|Readable)?Collection';

        return (string) preg_replace(
            ['/'.$collection.'\s*&\s*\w+<[^<>]*>/', '/(?:([\w\\\\]+)\[\]\|)'.$collection.'<[^<>]*>/', '/'.$collection.'<(?:\s*[\w-]+\s*,)?\s*([\w\\\\|]+)\s*>(?:\|[\w\\\\]+\[\])?/', '/'.$collection.'\|([\w\\\\]+)\[\]/', '/([\w\\\\]+)\[\]\|'.$collection.'\b/', '/(@(?:param|return|var)\s+(?:null\|)?)'.$collection.'(?=[\s|])/'],
            ['array', 'list<$1>', 'list<$1>', 'list<$1>', 'list<$1>', '$1array'],
            $doc,
        );
    }
}
