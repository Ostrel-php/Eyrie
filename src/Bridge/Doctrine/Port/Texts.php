<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Query\Expr as Expressions;
use Eyrie\Bridge\Doctrine\NotConvertible;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\PrettyPrinter\Standard;

/**
 * The value of the arguments of a query builder: texts, numbers and expressions of Doctrine. A part known only when the
 * code runs is replaced by a mark, which can be in the name of a parameter or be the one of a sorted property.
 *
 * @internal
 */
final class Texts
{
    /** @var array<string, Expr> the expressions replaced by a mark */
    public private(set) array $marked = [];
    /** @var array<string, string> the marks by code */
    private array $marks = [];

    public function __construct(private readonly Types $types)
    {
    }

    /**
     * @param array<string, mixed> $variables the builders, and the expressions of Doctrine
     *
     * @throws NotConvertible
     */
    public function value(Expr $expr, array $variables): mixed
    {
        if (null !== $text = $this->types->text($expr)) {
            return $text;
        }

        return match (true) {
            $expr instanceof Scalar\String_, $expr instanceof Scalar\Int_, $expr instanceof Scalar\Float_ => $expr->value,
            $expr instanceof Expr\BinaryOp\Concat => $this->text($expr->left, $variables).$this->text($expr->right, $variables),
            $expr instanceof Scalar\InterpolatedString => implode('', array_map(fn (Expr|InterpolatedStringPart $part) => $part instanceof InterpolatedStringPart ? $part->value : $this->text($part, $variables), $expr->parts)),
            $expr instanceof Expr\Cast\String_ => $this->text($expr->expr, $variables),
            $expr instanceof Expr\ConstFetch => match ($expr->name->toLowerString()) {
                'true' => true, 'false' => false, 'null' => null, default => $this->mark($expr),
            },
            $expr instanceof Expr\Array_ => $this->list($expr, $variables),
            $expr instanceof Expr\ClassConstFetch => $this->constant($expr),
            $expr instanceof Expr\New_ => $this->created($expr, $variables),
            $expr instanceof Expr\Variable && \is_string($expr->name) && isset($variables[$expr->name]) => $variables[$expr->name] instanceof Builder ? throw new NotConvertible('a query builder is a part of another one') : $variables[$expr->name],
            $expr instanceof Expr\ArrayDimFetch && $expr->dim instanceof Scalar\Int_ => \is_array($list = $this->value($expr->var, $variables)) ? $list[$expr->dim->value] ?? null : $this->mark($expr),
            $expr instanceof Expr\MethodCall => $this->called($expr, $variables),
            default => $this->mark($expr),
        };
    }

    /** @param array<string, mixed> $variables */
    public function text(Expr $expr, array $variables): string
    {
        $value = $this->value($expr, $variables);

        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : throw new NotConvertible('a part of the query is not a text: '.$this->code($expr));
    }

    /** The mark of a value that is only known when the code runs. */
    private function mark(Expr $expr): string
    {
        $mark = $this->marks[$this->code($expr)] ??= '__v'.\count($this->marks).'__';
        $this->marked[$mark] ??= $expr;

        return $mark;
    }

    private function code(Expr $expr): string
    {
        return new Standard()->prettyPrintExpr($expr);
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @return array<mixed>
     */
    private function list(Expr\Array_ $array, array $variables): array
    {
        $values = [];
        foreach ($array->items as $item) {
            if ($item->unpack || null !== $item->key) {
                throw new NotConvertible('a list of parts of the query that depends on the code: '.$this->code($array));
            }
            $values[] = $this->value($item->value, $variables);
        }

        return $values;
    }

    private function constant(Expr\ClassConstFetch $expr): mixed
    {
        $class = $expr->class instanceof Name ? Source::name($expr->class) : null;
        $name = $expr->name instanceof Identifier ? $expr->name->toString() : '';
        if ('class' === $name && null !== $class) {
            return $class;
        }
        $constant = null === $class ? '' : $class.'::'.$name;

        return \defined($constant) ? \constant($constant) : $this->mark($expr);
    }

    /** @param array<string, mixed> $variables */
    private function created(Expr\New_ $new, array $variables): mixed
    {
        $class = $new->class instanceof Name ? Source::name($new->class) : '';

        return str_starts_with($class, Expressions::class) && class_exists($class) ? new $class(...$this->arguments($new->args, $variables)) : $this->mark($new);
    }

    /** @param array<string, mixed> $variables */
    private function called(Expr\MethodCall $call, array $variables): mixed
    {
        $name = $call->name instanceof Identifier ? $call->name->toString() : '';
        $receiver = $call->var instanceof Expr\Variable && \is_string($call->var->name) ? $variables[$call->var->name] ?? null : null;
        if ($receiver instanceof Builder) {
            return match ($name) {
                'expr' => $receiver->query->expr(),
                'getRootAliases' => $receiver->query->getRootAliases(),
                'getRootAlias' => $receiver->query->getRootAliases()[0] ?? '',
                'createNamedParameter' => $this->named($receiver, $call),
                default => $this->mark($call),
            };
        }
        if ('expr' === $name || 'getExpressionBuilder' === $name) {
            return new Expressions();
        }
        $receiver ??= $call->var instanceof Expr\MethodCall || $call->var instanceof Expr\New_ ? $this->value($call->var, $variables) : null;
        if (!\is_object($receiver) || !str_starts_with($receiver::class, Expressions::class) || !method_exists($receiver, $name)) {
            return $this->mark($call);
        }

        return $receiver->{$name}(...$this->arguments($call->args, $variables));
    }

    private function named(Builder $builder, Expr\MethodCall $call): string
    {
        $placeholder = $builder->query->createNamedParameter(null);
        $builder->parameters[ltrim($placeholder, ':')] = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : throw new NotConvertible('createNamedParameter() without a value');

        return $placeholder;
    }

    /**
     * @param array<mixed>         $args
     * @param array<string, mixed> $variables
     *
     * @return array<int|string, mixed>
     */
    public function arguments(array $args, array $variables): array
    {
        $values = [];
        foreach ($args as $arg) {
            if (!$arg instanceof Arg) {
                throw new NotConvertible('an argument of the query builder is missing');
            }
            $value = $this->value($arg->value, $variables);
            if ($arg->unpack) {
                array_push($values, ...\is_array($value) ? $value : throw new NotConvertible('the arguments of the query builder are in a variable: '.$this->code($arg->value)));
            } elseif (null !== $arg->name) {
                $values[$arg->name->toString()] = $value;
            } else {
                $values[] = $value;
            }
        }

        return $values;
    }
}
