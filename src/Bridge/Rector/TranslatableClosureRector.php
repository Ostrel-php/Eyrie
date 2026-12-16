<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Rector;

use Eyrie\Closure\Warmer;
use Eyrie\Database;
use Eyrie\Groups;
use Eyrie\Query;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Rector\PhpParser\AstResolver;
use Rector\Rector\AbstractRector;

/**
 * Writes the closures of a query with what can be translated to SQL, when there is an equivalent: the property that a getter
 * returns, mb_substr() and mb_strpos(), comparisons with null. What PHP computes before the query is left alone.
 */
final class TranslatableClosureRector extends AbstractRector
{
    private const array FUNCTIONS = ['substr' => 'mb_substr', 'strpos' => 'mb_strpos'];

    public function __construct(private readonly AstResolver $classes)
    {
    }

    public function getNodeTypes(): array
    {
        return [Expr\MethodCall::class];
    }

    /** @param Expr\MethodCall $node */
    public function refactor(Node $node): ?Node
    {
        if (!$node->name instanceof Identifier || !isset(Warmer::OPERATORS[$node->name->toString()]) || [] === array_intersect([Query::class, Groups::class, Database::class], $this->getType($node->var)->getObjectClassNames())) {
            return null;
        }
        $changed = false;
        foreach ($node->args as $arg) {
            $closure = $arg instanceof Arg ? $arg->value : null;
            if ($closure instanceof Expr\ArrowFunction || $closure instanceof Expr\Closure) {
                $changed = $this->closure($closure, []) || $changed;
            }
        }

        return $changed ? $node : null;
    }

    /** @param list<string> $row the variables that hold a row of the database, around the closure */
    private function closure(Expr\ArrowFunction|Expr\Closure $closure, array $row): bool
    {
        foreach ($closure->params as $param) {
            $row[] = (string) $this->getName($param);
        }
        $changed = false;
        if ($closure instanceof Expr\ArrowFunction) {
            $closure->expr = $this->expression($closure->expr, $row, $changed);
        } else {
            foreach ($closure->stmts as $statement) {
                if ($statement instanceof Node\Stmt\Return_ && null !== $statement->expr) {
                    $statement->expr = $this->expression($statement->expr, $row, $changed);
                }
            }
        }

        return $changed;
    }

    /** @param list<string> $row */
    private function expression(Expr $expr, array $row, bool &$changed): Expr
    {
        if (!$this->dependsOn($expr, $row)) {
            return $expr; // computed by PHP, before the query
        }
        $new = $this->replace($expr, $row) ?? $expr;
        $changed = $changed || $new !== $expr;
        foreach ($new->getSubNodeNames() as $name) {
            $child = $new->$name;
            if ($child instanceof Expr\ArrowFunction || $child instanceof Expr\Closure) {
                continue;
            }
            if ($child instanceof Expr) {
                $new->$name = $this->expression($child, $row, $changed);
            } elseif (\is_array($child)) {
                foreach ($child as $item) {
                    if (!$item instanceof Arg && !$item instanceof Node\ArrayItem) {
                        continue;
                    }
                    if ($item->value instanceof Expr\ArrowFunction || $item->value instanceof Expr\Closure) {
                        // array_any($u->orders, fn(Order $o) => ...): its elements are rows too, unlike the ones of a list of PHP
                        $isRow = array_any($child, fn (mixed $other) => $other !== $item && $other instanceof Arg && $this->dependsOn($other->value, $row));
                        $changed = ($isRow ? $this->closure($item->value, $row) : $this->body($item->value, $row)) || $changed;
                        continue;
                    }
                    $item->value = $this->expression($item->value, $row, $changed);
                }
            }
        }

        return $new;
    }

    /**
     * A closure whose parameters are values of PHP, as the ones of `array_any($words, fn(string $w) => ...)`.
     *
     * @param list<string> $row
     */
    private function body(Expr\ArrowFunction|Expr\Closure $closure, array $row): bool
    {
        $own = array_map(fn (Node\Param $param) => (string) $this->getName($param), $closure->params);
        $changed = false;
        if ($closure instanceof Expr\ArrowFunction) {
            $closure->expr = $this->expression($closure->expr, array_values(array_diff($row, $own)), $changed);
        }

        return $changed;
    }

    /** @param list<string> $row */
    private function replace(Expr $expr, array $row): ?Expr
    {
        $negated = $expr instanceof Expr\BooleanNot ? $expr->expr : null;
        if ($negated instanceof Expr\Isset_ && 1 === \count($negated->vars)) {
            return new Expr\BinaryOp\Identical($this->nullsafe($negated->vars[0]), self::null());
        }
        if ($expr instanceof Expr\Isset_) {
            $conditions = array_map(fn (Expr $value) => new Expr\BinaryOp\NotIdentical($this->nullsafe($value), self::null()), $expr->vars);

            return array_reduce($conditions, static fn (?Expr $all, Expr $condition) => null === $all ? $condition : new Expr\BinaryOp\BooleanAnd($all, $condition));
        }
        $call = $negated ?? $expr;
        $argument = $call instanceof Expr\FuncCall && $this->isName($call, 'is_null') ? $call->args[0] ?? null : null;
        if ($argument instanceof Arg) {
            return null === $negated ? new Expr\BinaryOp\Identical($argument->value, self::null()) : new Expr\BinaryOp\NotIdentical($argument->value, self::null());
        }
        $function = $expr instanceof Expr\FuncCall && $expr->name instanceof Name ? self::FUNCTIONS[$expr->name->toLowerString()] ?? null : null;
        if (null !== $function) {
            return new Expr\FuncCall(new Name($function), $expr->args);
        }
        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && [] === $expr->args && $expr->name instanceof Identifier) {
            $property = $this->property($expr->var, $expr->name->toString());
            if (null !== $property) {
                return $expr instanceof Expr\MethodCall ? new Expr\PropertyFetch($expr->var, $property) : new Expr\NullsafePropertyFetch($expr->var, $property);
            }
        }

        return null;
    }

    /** isset($o->user->country->code) reads a null on the way without error: `$o->user->country?->code`. */
    private function nullsafe(Expr $expr): Expr
    {
        if (!$expr instanceof Expr\PropertyFetch) {
            return $expr;
        }
        $var = $this->nullsafe($expr->var);

        return TypeCombinator::containsNull($this->type($expr->var)) ? new Expr\NullsafePropertyFetch($var, $expr->name) : new Expr\PropertyFetch($var, $expr->name);
    }

    /** The type of a property, also read from a value that can be null: PHPStan then reports an error instead. */
    private function type(Expr $expr): Type
    {
        $class = $expr instanceof Expr\PropertyFetch ? TypeCombinator::removeNull($this->type($expr->var))->getObjectClassReflections()[0] ?? null : null;
        $name = $expr instanceof Expr\PropertyFetch ? (string) $this->getName($expr->name) : '';

        return true === $class?->hasNativeProperty($name) ? $class->getNativeProperty($name)->getReadableType() : $this->getType($expr);
    }

    /** The public property that a method returns as it is, null when it does something else. */
    private function property(Expr $object, string $method): ?string
    {
        $class = TypeCombinator::removeNull($this->getType($object))->getObjectClassReflections()[0] ?? null;
        $statements = null === $class ? null : $this->statements($class, $method);
        $value = 1 === \count($statements ?? []) && $statements[0] instanceof Node\Stmt\Return_ ? $statements[0]->expr : null;
        if (null === $class || !$value instanceof Expr\PropertyFetch || !$this->isName($value->var, 'this') || !$value->name instanceof Identifier) {
            return null;
        }
        $property = $value->name->toString();

        return $class->hasNativeProperty($property) && $class->getNativeProperty($property)->isPublic() ? $property : null;
    }

    /** @return array<Node\Stmt>|null the body of a method without parameter */
    private function statements(ClassReflection $class, string $name): ?array
    {
        foreach ([$class, ...$class->getTraits(true), ...$class->getParents()] as $candidate) {
            $method = $this->classes->resolveClassFromClassReflection($candidate)?->getMethod($name);
            if (null !== $method) {
                return [] === $method->params ? $method->stmts : null;
            }
        }

        return null;
    }

    /** @param list<string> $variables */
    private function dependsOn(Node $node, array $variables): bool
    {
        return null !== new NodeFinder()->findFirst($node, fn (Node $found) => $found instanceof Expr\Variable && \in_array($this->getName($found), $variables, true));
    }

    private static function null(): Expr\ConstFetch
    {
        return new Expr\ConstFetch(new Name('null'));
    }
}
