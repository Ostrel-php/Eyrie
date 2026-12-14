<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression as E;
use Eyrie\Expression\Op;
use Eyrie\Mapping\Metadata;

/**
 * Expression tree -> SQL fragments (PostgreSQL).
 *
 * A fragment is a list of "parts": static SQL (string) or an instruction rendered at run time
 * from the captured value (Renderer). This lets the SQL be cached while still handling
 * `= NULL` -> `IS NULL` and IN lists of variable size.
 *
 * @phpstan-type Parts list<string|array<mixed>>
 * @phpstan-type Part string|array{0: 'p', 1: int, 2: 'prefix'|'suffix'|'contains'|null}|array{0: 'eq', 1: int, 2: Parts, 3: bool, 4: bool}|array{0: 'in', 1: int, 2: Parts}
 * @phpstan-type Arg array{0: 'c', 1: int, 2: ?string}|array{0: 'v', 1: int}
 * @phpstan-type Plan array{shape: 'new'|'array'|'scalar', class: ?class-string, args: array<int|string, Arg>}
 */
final readonly class SqlTranslator
{
    private const array OPERATORS = [
        Op::Eq->name => ' = ', Op::Neq->name => ' <> ', Op::Lt->name => ' < ', Op::Lte->name => ' <= ',
        Op::Gt->name => ' > ', Op::Gte->name => ' >= ', Op::And->name => ' AND ', Op::Or->name => ' OR ',
        Op::Add->name => ' + ', Op::Sub->name => ' - ', Op::Mul->name => ' * ', Op::Div->name => ' / ',
        Op::Mod->name => ' % ', Op::Concat->name => ' || ',
    ];

    private const array FUNCTIONS = [
        'lower' => 'LOWER', 'upper' => 'UPPER', 'trim' => 'TRIM', 'abs' => 'ABS',
        'length' => 'CHAR_LENGTH', 'byteLength' => 'OCTET_LENGTH',
    ];

    private const array LIKE = ['startsWith' => 'prefix', 'endsWith' => 'suffix', 'contains' => 'contains'];

    public function __construct(private Metadata $meta, private string $alias = 't0')
    {
    }

    /** @return Parts */
    public function expression(E\Node $n): array
    {
        return match (true) {
            $n instanceof E\Member => [$this->alias.'."'.$this->meta->field($n->property)['column'].'"'],
            $n instanceof E\Literal => [match (true) {
                null === $n->value => 'NULL',
                \is_bool($n->value) => $n->value ? 'TRUE' : 'FALSE',
                default => (string) $n->value,
            }],
            $n instanceof E\Captured => [['p', $n->slot, null]],
            $n instanceof E\Binary => $this->binary($n),
            $n instanceof E\Not => self::merge('NOT (', $this->expression($n->operand), ')'),
            $n instanceof E\Conditional => self::merge('CASE WHEN ', $this->expression($n->condition), ' THEN ', $this->expression($n->then), ' ELSE ', $this->expression($n->else), ' END'),
            $n instanceof E\Call => $this->call($n),
            default => throw new UntranslatableExpression('Node not supported here: '.$n::class),
        };
    }

    /**
     * @return array{parts: Parts, plan: Plan}
     */
    public function select(E\Node $n): array
    {
        $items = match (true) {
            $n instanceof E\NewObject => $n->args,
            $n instanceof E\ArrayLiteral => $n->items,
            default => [0 => $n],
        };
        $columns = $plan = [];
        foreach ($items as $key => $item) {
            if ($item instanceof E\Captured) {
                $plan[$key] = ['v', $item->slot]; // local value: no need to go through the database
                continue;
            }
            $plan[$key] = ['c', \count($columns), $item instanceof E\Member ? $item->property : null];
            $columns[] = $this->expression($item);
        }

        $parts = [];
        foreach ($columns as $i => $column) {
            $parts = self::merge($parts, $i > 0 ? ', ' : '', $column);
        }

        return ['parts' => $parts, 'plan' => [
            'shape' => match (true) {
                $n instanceof E\NewObject => 'new', $n instanceof E\ArrayLiteral => 'array', default => 'scalar',
            },
            'class' => $n instanceof E\NewObject ? $n->class : null,
            'args' => $plan,
        ]];
    }

    /** @return Parts */
    private function binary(E\Binary $n): array
    {
        if (Op::Coalesce === $n->op) {
            return self::merge('COALESCE(', $this->expression($n->left), ', ', $this->expression($n->right), ')');
        }
        if (Op::Eq !== $n->op && Op::Neq !== $n->op) {
            return self::merge('(', $this->expression($n->left), self::OPERATORS[$n->op->name], $this->expression($n->right), ')');
        }

        [$left, $right] = [$n->left, $n->right];
        if (self::isNull($left) || ($left instanceof E\Captured && !$right instanceof E\Captured)) {
            [$left, $right] = [$right, $left];
        }
        $negated = Op::Neq === $n->op;
        if (self::isNull($right)) {
            return self::merge('(', $this->expression($left), $negated ? ' IS NOT NULL)' : ' IS NULL)');
        }
        // PHP: null !== 'x' is true; SQL: NULL <> 'x' is unknown. Compensate to keep PHP semantics.
        $compensate = $negated && $this->nullable($left) && !$this->nullable($right);
        if ($right instanceof E\Captured) {
            return [['eq', $right->slot, $this->expression($left), $negated, $compensate]];
        }
        $sql = self::merge('(', $this->expression($left), self::OPERATORS[$n->op->name], $this->expression($right), ')');

        return $compensate ? self::merge('(', $sql, ' OR ', $this->expression($left), ' IS NULL)') : $sql;
    }

    /** @return Parts */
    private function call(E\Call $n): array
    {
        if (isset(self::LIKE[$n->function]) || 'in' === $n->function) {
            $value = $n->args[1] ?? null;
            if (!$value instanceof E\Captured) {
                // shortcut: a pattern depending on a column (str_contains($u->a, $u->b)) is not supported, add it with POSITION() when needed.
                throw new UntranslatableExpression("The second argument of {$n->function}() must not depend on the entity");
            }

            return 'in' === $n->function
                ? [['in', $value->slot, $this->expression($n->args[0])]]
                : self::merge('(', $this->expression($n->args[0]), ' LIKE ', [['p', $value->slot, self::LIKE[$n->function]]], ')');
        }
        $sql = self::FUNCTIONS[$n->function] ?? throw new UntranslatableExpression("Unknown function: {$n->function}");

        return self::merge($sql.'(', $this->expression($n->args[0]), ')');
    }

    private function nullable(E\Node $n): bool
    {
        return $n instanceof E\Member && $this->meta->field($n->property)['nullable'];
    }

    private static function isNull(E\Node $n): bool
    {
        return $n instanceof E\Literal && null === $n->value;
    }

    /**
     * Concatenates parts, merging adjacent strings (less work when rendering).
     *
     * @param string|Parts ...$chunks
     *
     * @return Parts
     */
    public static function merge(string|array ...$chunks): array
    {
        $out = [];
        foreach ($chunks as $chunk) {
            foreach (\is_string($chunk) ? [$chunk] : $chunk as $part) {
                if (\is_string($part) && [] !== $out && \is_string($out[array_key_last($out)])) {
                    $out[array_key_last($out)] .= $part;
                } elseif ('' !== $part) {
                    $out[] = $part;
                }
            }
        }

        return $out;
    }
}
