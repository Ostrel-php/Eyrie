<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression as E;
use Eyrie\Expression\Op;
use Eyrie\Mapping\Converter;

/**
 * Expression tree -> MongoDB, with a mark where a captured value goes: see MongoRenderer.
 *
 * A condition is written in the query language when it can, as it uses the indexes. It is an expression (`$expr`)
 * otherwise, which computes and compares fields, but uses no index.
 *
 * @phpstan-import-type Plan from MongoLanguage
 *
 * @internal
 */
final class MongoTranslator
{
    private const array COMPARISONS = [
        Op::Eq->name => '$eq', Op::Neq->name => '$ne', Op::Lt->name => '$lt', Op::Lte->name => '$lte', Op::Gt->name => '$gt', Op::Gte->name => '$gte',
    ];
    /** The comparison with its operands in the other order. */
    private const array REVERSED = ['$lt' => '$gt', '$lte' => '$gte', '$gt' => '$lt', '$gte' => '$lte'];
    private const array SEARCHES = ['startsWith', 'endsWith', 'contains'];
    private const array TRIM = ['trim' => '$trim', 'ltrim' => '$ltrim', 'rtrim' => '$rtrim'];
    /** The letters of format() in `$dateToString`. */
    private const array DATE_LETTERS = [
        'Y' => '%Y', 'm' => '%m', 'd' => '%d', 'H' => '%H', 'i' => '%M', 's' => '%S', 'v' => '%L', 'N' => '%u', 'o' => '%G', 'W' => '%V',
        'F' => '%B', 'M' => '%b',
    ];

    /** @param non-empty-list<Variable> $variables the parameters of the closure and of the ones nested in it, outermost first */
    public function __construct(private array $variables)
    {
    }

    public static function of(DocumentMetadata $document): self
    {
        return new self([new Variable($document, null, 0)]);
    }

    /**
     * A condition of `$match`.
     *
     * @return array<string, mixed>
     */
    public function predicate(E\Node $n): array
    {
        $choice = $this->choice($n, $this->predicate(...));
        if (null !== $choice) {
            return $choice;
        }
        if ($n instanceof E\Binary && (Op::And === $n->op || Op::Or === $n->op)) {
            return self::mark(Op::And === $n->op ? 'and' : 'or', [$this->predicate($n->left), $this->predicate($n->right)]);
        }
        if ($n instanceof E\Not) {
            return self::mark('not', $this->predicate($n->operand));
        }
        try {
            return $this->whole($n, 0);
        } catch (NeedsExpression) {
            $expression = self::mark('expression', $this->expression($n));
            $necessary = $this->necessary($n, 0);

            // an index finds the documents that may match, and the expression checks them
            return null === $necessary ? $expression : self::mark('and', [$necessary, $expression]);
        }
    }

    /**
     * `$search === null || ...`: decided in PHP, where the other side is not evaluated either.
     *
     * @param \Closure(E\Node): mixed $translate
     *
     * @return array<string, mixed>|null
     */
    private function choice(E\Node $n, \Closure $translate): ?array
    {
        if (!$n instanceof E\Binary || (Op::And !== $n->op && Op::Or !== $n->op)) {
            return null;
        }
        foreach ([[$n->left, $n->right], [$n->right, $n->left]] as [$local, $other]) {
            if ($local instanceof E\Captured) {
                return Op::Or === $n->op ? self::mark('choose', $local->slot, true, $translate($other)) : self::mark('choose', $local->slot, $translate($other), false);
            }
        }

        return null;
    }

    /**
     * A condition in the query language, on the parameters of a frame.
     *
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function query(E\Node $n, int $frame): array
    {
        $choice = $this->choice($n, fn (E\Node $other) => $this->whole($other, $frame));
        if (null !== $choice) {
            return $choice;
        }

        return match (true) {
            $n instanceof E\Literal && \is_bool($n->value) => self::mark('and', $n->value ? [] : [false]),
            $n instanceof E\Captured => self::mark('when', $n->slot),
            $n instanceof E\Not => self::mark('not', $this->whole($n->operand, $frame)),
            $n instanceof E\Member => self::mark('compare', $this->boolean($this->field($n, $frame))->path, '$eq', true),
            $n instanceof E\Each => self::mark('each', 'any' === $n->function, $n->slot, $this->whole($n->condition, $frame), false),
            $n instanceof E\Binary && (Op::And === $n->op || Op::Or === $n->op) => self::mark(Op::And === $n->op ? 'and' : 'or', [$this->whole($n->left, $frame), $this->whole($n->right, $frame)]),
            $n instanceof E\Binary && isset(self::COMPARISONS[$n->op->name]) => $this->comparison($n, $frame),
            $n instanceof E\Call && \in_array($n->function, self::SEARCHES, true) => $this->search($n, $frame),
            $n instanceof E\Call && 'in' === $n->function => $this->in($n, $frame),
            $n instanceof E\Call && ('any' === $n->function || 'all' === $n->function) => $this->elements($n, $frame),
            default => throw new NeedsExpression(),
        };
    }

    /**
     * A condition that stands alone: the one of the element of a list itself has no field, and only goes in `$elemMatch`.
     *
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function whole(E\Node $n, int $frame): array
    {
        $condition = $this->query($n, $frame);

        return self::isBare($condition) ? throw new NeedsExpression() : $condition;
    }

    /** @param array<string, mixed> $condition */
    private static function isBare(array $condition): bool
    {
        $mark = $condition[MongoRenderer::MARK] ?? null;

        return \is_array($mark) && (\in_array($mark[0], ['compare', 'in', 'regex'], true) && '' === $mark[1] || 'operators' === $mark[0]);
    }

    /** @throws NeedsExpression when it is not a field of the frame */
    private function field(E\Node $n, int $frame): Place
    {
        $place = $n instanceof E\Member ? $this->place($n) : throw new NeedsExpression();

        return $frame === $place->variable->frame ? $place : throw new NeedsExpression();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function comparison(E\Binary $n, int $frame): array
    {
        $operator = self::COMPARISONS[$n->op->name] ?? throw new LogicException('Not a comparison');
        [$left, $right] = [$n->left, $n->right];
        if (self::isValue($left)) {
            [$left, $right, $operator] = [$right, $left, self::REVERSED[$operator] ?? $operator];
        }
        $isEquality = '$eq' === $operator || '$ne' === $operator;
        if ($left instanceof E\Call && 'lower' === $left->function && $right instanceof E\Captured && $isEquality) {
            $condition = self::mark('regex', $this->field($left->args[0], $frame)->path, 'equals', $right->slot, true);

            return '$eq' === $operator ? $condition : self::mark('not', self::isBare($condition) ? throw new NeedsExpression() : $condition);
        }
        $place = $this->field($left, $frame);
        if (!self::isValue($right)) {
            throw new NeedsExpression();
        }
        if ($place->type->isFree() && !($right instanceof E\Literal && null === $right->value)) {
            throw new NeedsExpression(); // `$eq` looks into a list
        }
        if (!$isEquality && FieldType::VALUE !== $place->type->kind) {
            throw new UntranslatableExpression("\"{$place->path}\" holds ".(FieldType::LIST === $place->type->kind ? 'a list' : 'an object').': only === and !== can compare it');
        }

        return self::mark('compare', $place->path, $operator, self::value($right, $place->type));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function search(E\Call $n, int $frame): array
    {
        [$subject, $text] = $n->args;
        $ignoresCase = $subject instanceof E\Call && 'lower' === $subject->function;
        $place = $this->field($ignoresCase ? $subject->args[0] : $subject, $frame);

        return $text instanceof E\Captured ? self::mark('regex', $place->path, $n->function, $text->slot, $ignoresCase) : throw new NeedsExpression();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function in(E\Call $n, int $frame): array
    {
        [$value, $list] = $n->args;
        if ($list instanceof E\Captured) {
            $place = $this->field($value, $frame);

            return $place->type->isFree() || FieldType::LIST === $place->type->kind ? throw new NeedsExpression() : self::mark('in', $place->path, $list->slot);
        }
        $place = $this->list($this->field($list, $frame));

        return self::isValue($value)
            ? self::mark('elements', $place->path, self::mark('compare', '', '$eq', self::value($value, $place->type->element)))
            : throw new NeedsExpression();
    }

    /**
     * array_any() and array_all() on a list: `$elemMatch`, or no element that does not match.
     *
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function elements(E\Call $n, int $frame): array
    {
        [$member, $closure] = $n->args;
        $place = $this->list($this->field($member, $frame));
        $condition = $this->inside($place, $closure, fn (E\Node $body, int $inner) => $this->element($body, $inner, 'all' === $n->function));

        return 'any' === $n->function ? self::mark('elements', $place->path, $condition) : self::mark('not', self::mark('elements', $place->path, $condition));
    }

    /**
     * Translates the closure given to a function on a list, whose parameter is an element.
     *
     * @template T
     *
     * @param \Closure(E\Node, int): T $translate
     *
     * @return T
     */
    private function inside(Place $list, E\Node $closure, \Closure $translate): mixed
    {
        $frame = \count($this->variables);
        $around = $this->variables;
        $this->variables[] = new Variable(null, $list->type->element, $frame, 'v'.$frame);
        try {
            return $translate($closure instanceof E\Lambda ? $closure->body : throw new LogicException('A function on a list has a closure'), $frame);
        } finally {
            $this->variables = $around;
        }
    }

    /**
     * A condition of `$elemMatch`: on the fields of an element, or on the element itself.
     *
     * @return array<string, mixed>
     *
     * @throws NeedsExpression
     */
    private function element(E\Node $n, int $frame, bool $isNegated): array
    {
        if ($n instanceof E\Not) {
            return $this->element($n->operand, $frame, !$isNegated);
        }
        $conditions = [];
        foreach (self::conjunction($n) as $part) {
            $condition = $this->query($part, $frame);
            if (!self::isBare($condition)) {
                $condition = $this->whole($n, $frame);

                return $isNegated ? self::mark('not', $condition) : $condition;
            }
            $mark = $condition[MongoRenderer::MARK];
            \assert(\is_array($mark));
            $operator = match ($mark[0]) {
                'compare' => $mark[2],
                'in' => '$in',
                default => '$regex',
            };
            \assert(\is_string($operator));
            if (isset($conditions[$operator])) {
                throw new NeedsExpression(); // `{ $ne: 1, $ne: 2 }`
            }
            $conditions[$operator] = $condition;
        }

        return self::mark('operators', array_values($conditions), $isNegated);
    }

    /** @return non-empty-list<E\Node> the conditions of `a && b && c` */
    private static function conjunction(E\Node $n): array
    {
        return $n instanceof E\Binary && Op::And === $n->op ? [...self::conjunction($n->left), ...self::conjunction($n->right)] : [$n];
    }

    /**
     * What the query language can say of a condition: a document that matches the condition matches it too.
     *
     * @return array<string, mixed>|null
     */
    private function necessary(E\Node $n, int $frame): ?array
    {
        if ($n instanceof E\Binary && Op::And === $n->op) {
            $conditions = array_values(array_filter([$this->necessary($n->left, $frame), $this->necessary($n->right, $frame)]));

            return [] === $conditions ? null : self::mark('and', $conditions);
        }
        try {
            return $this->whole($n, $frame);
        } catch (NeedsExpression) {
        }
        if (!$n instanceof E\Call || 'any' !== $n->function) {
            return null;
        }
        try {
            $place = $this->list($this->field($n->args[0], $frame));
        } catch (NeedsExpression) {
            return null;
        }
        $condition = $this->inside($place, $n->args[1], $this->necessary(...));

        return null === $condition ? null : self::mark('elements', $place->path, $condition);
    }

    /**
     * A key of the order: a field, which an index sorts, or a computed value.
     *
     * @return array{path: ?string, value: mixed}
     */
    public function order(E\Node $n): array
    {
        $type = $this->type($n);
        if (null !== $type && \in_array($type->kind, [FieldType::LIST, FieldType::OBJECT], true)) {
            throw new UntranslatableExpression('The results are sorted by a single value, and not by a list nor an object');
        }

        return ['path' => $n instanceof E\Member ? $this->place($n)->path : null, 'value' => $this->expression($n)];
    }

    /**
     * A projection: the fields that the server computes, and how to build each result from them.
     *
     * @return array{fields: array<string, mixed>, plan: Plan}
     */
    public function select(E\Node $n): array
    {
        $items = match (true) {
            $n instanceof E\NewObject => $n->args,
            $n instanceof E\ArrayLiteral => $n->items,
            default => [0 => $n],
        };
        $fields = $args = [];
        foreach ($items as $name => $item) {
            if ($item instanceof E\Captured) {
                $args[$name] = ['slot', $item->slot];
                continue;
            }
            $type = $this->type($item);
            if (FieldType::REFERENCE === $type?->kind || FieldType::REFERENCE === $type?->element?->kind) {
                throw new UntranslatableExpression('A document cannot be selected in another one: select its key, or load it with include()');
            }
            $args[$name] = ['field', $type?->export()];
            $fields['c'.\count($fields)] = $this->expression($item);
        }

        return ['fields' => $fields, 'plan' => [
            'shape' => match (true) {
                $n instanceof E\NewObject => 'new', $n instanceof E\ArrayLiteral => 'array', default => 'scalar',
            },
            'class' => $n instanceof E\NewObject ? $n->class : null,
            'args' => $args,
        ]];
    }

    /** An expression of an aggregation. */
    public function expression(E\Node $n): mixed
    {
        $choice = $this->choice($n, $this->expression(...));
        if (null !== $choice) {
            return $choice;
        }

        return match (true) {
            $n instanceof E\Literal => ['$literal' => $n->value],
            $n instanceof E\Captured => ['$literal' => self::mark('value', $n->slot)],
            $n instanceof E\Member => $this->place($n)->expression(),
            $n instanceof E\Not => ['$not' => [$this->expression($n->operand)]],
            $n instanceof E\Conditional && $n->condition instanceof E\Captured => self::mark('choose', $n->condition->slot, $this->expression($n->then), $this->expression($n->else)),
            $n instanceof E\Conditional => ['$cond' => [$this->expression($n->condition), $this->expression($n->then), $this->expression($n->else)]],
            $n instanceof E\Binary => $this->binary($n),
            $n instanceof E\Each => self::mark('each', 'any' === $n->function, $n->slot, $this->expression($n->condition), true),
            $n instanceof E\Call => $this->call($n),
            $n instanceof E\Subquery => throw new UntranslatableExpression('MongoDB cannot run a query for each document: query the other documents first, then use in_array() with their list'),
            $n instanceof E\DatabaseFunction => throw new UntranslatableExpression("{$n->callable}() is a function of an SQL database"),
            $n instanceof E\NewObject => throw new UntranslatableExpression('new is only translated as the result of select() or groupBy(), or as a new value in update()'),
            default => throw new UntranslatableExpression('Node not supported here: '.$n::class),
        };
    }

    private function binary(E\Binary $n): mixed
    {
        if (Op::Eq === $n->op || Op::Neq === $n->op) {
            $this->checkComparable($n->left, $n->right);

            return [self::COMPARISONS[$n->op->name] => [$this->compared($n->left, $n->right), $this->compared($n->right, $n->left)]];
        }
        $left = Op::Concat === $n->op ? $this->text($n->left) : $this->expression($n->left);
        $right = Op::Concat === $n->op ? $this->text($n->right) : $this->expression($n->right);
        if (\in_array($n->op, [Op::Add, Op::Sub, Op::Mul, Op::Div, Op::Mod], true)) {
            $this->checkNumber($n->left);
            $this->checkNumber($n->right);
        }
        // null is before every value: a comparison with it is false (ADR 0006)
        $ordered = static fn (string $operator, E\Node $node, mixed $smallest): array => $node instanceof E\Literal
            ? [$operator => [$left, $right]]
            : ['$and' => [['$gt' => [$smallest, null]], [$operator => [$left, $right]]]];

        return match ($n->op) {
            Op::And => ['$and' => [$left, $right]],
            Op::Or => ['$or' => [$left, $right]],
            Op::Lt => $ordered('$lt', $n->left, $left),
            Op::Lte => $ordered('$lte', $n->left, $left),
            Op::Gt => $ordered('$gt', $n->right, $right),
            Op::Gte => $ordered('$gte', $n->right, $right),
            Op::Add => ['$add' => [$left, $right]],
            Op::Sub => ['$subtract' => [$left, $right]],
            Op::Mul => ['$multiply' => [$left, $right]],
            Op::Div => ['$divide' => [$left, $right]],
            Op::Mod => ['$mod' => [$left, $right]],
            Op::Concat => ['$concat' => [$left, $right]],
            Op::Coalesce => ['$ifNull' => [$left, $right]],
        };
    }

    /** One side of an equality: a captured value is checked against the field on the other side. */
    private function compared(E\Node $n, E\Node $other): mixed
    {
        return $n instanceof E\Captured && $other instanceof E\Member ? ['$literal' => self::value($n, $this->place($other)->type)] : $this->expression($n);
    }

    private function checkComparable(E\Node $left, E\Node $right): void
    {
        $types = array_map(fn (E\Node $n) => $n instanceof E\Member ? $this->place($n)->type : null, [$left, $right]);
        if (null !== $types[0] && null !== $types[1] && $types[0]->kind !== $types[1]->kind && [FieldType::REFERENCE] !== array_unique(array_filter([$types[0]->kind, $types[1]->kind], static fn (string $kind) => FieldType::VALUE !== $kind))) {
            throw new UntranslatableExpression('A list or an object is compared with one of the same type');
        }
    }

    private function checkNumber(E\Node $n): void
    {
        $type = $this->type($n);
        if (null !== $type && !$type->isNumber()) {
            throw new UntranslatableExpression('MongoDB computes with numbers only: this value is stored as '.(FieldType::VALUE === $type->kind ? "a {$type->class}" : "a {$type->kind}"));
        }
    }

    /** One side of a concatenation. */
    private function text(E\Node $n): mixed
    {
        return 'string' === $this->type($n)?->class ? $this->expression($n) : ['$toString' => $this->expression($n)];
    }

    /** A text for a function that refuses null. */
    private function string(E\Node $n): mixed
    {
        return false !== $this->type($n)?->nullable ? ['$ifNull' => [$this->expression($n), '']] : $this->expression($n);
    }

    private function call(E\Call $n): mixed
    {
        $args = $n->args;

        return match ($n->function) {
            'any', 'all' => $this->mapped($n),
            'count' => ['$size' => $this->list($this->member($args[0]))->expression()],
            'in' => ['$in' => [
                $this->expression($args[0]),
                $args[1] instanceof E\Captured ? ['$literal' => self::mark('list', $args[1]->slot)] : $this->list($this->member($args[1]))->expression(),
            ]],
            'asciiLower' => ['$toLower' => $this->expression($args[0])],
            'lower' => throw new UntranslatableExpression('MongoDB cannot write a text in lower case with its accents: mb_strtolower() can only be compared with a value, or searched. strtolower() changes the letters without accent'),
            'upper' => throw new UntranslatableExpression('MongoDB cannot write a text in upper case with its accents: compare it in lower case, with mb_strtolower()'),
            'asciiUpper' => ['$toUpper' => $this->expression($args[0])],
            'length' => ['$strLenCP' => $this->string($args[0])],
            'byteLength' => ['$strLenBytes' => $this->string($args[0])],
            'startsWith' => ['$eq' => [['$indexOfCP' => [$this->expression($args[0]), $this->string($args[1])]], 0]],
            'contains' => ['$gte' => [['$indexOfCP' => [$this->expression($args[0]), $this->string($args[1])]], 0]],
            'endsWith' => $this->endsWith($args[0], $args[1]),
            'position' => $this->position($args),
            'trim', 'ltrim', 'rtrim' => [self::TRIM[$n->function] => ['input' => $this->expression($args[0]), 'chars' => ['$literal' => ($args[1] ?? null) instanceof E\Captured ? self::mark('characters', $args[1]->slot) : " \n\r\t\v\0"]]],
            'substring' => self::mark('substring', $this->string($args[0]), self::integer($args[1] ?? null), self::integer($args[2] ?? null)),
            'abs' => ['$abs' => $this->number($args[0])],
            'sqrt' => ['$sqrt' => $this->number($args[0])],
            'modify', 'setTimezone' => $this->instant($n),
            'format' => ['$dateToString' => [
                'date' => $this->instant($args[0]),
                'format' => self::dateFormat($args[1]),
                'timezone' => self::mark('zone', $this->zone($args[0])),
            ]],
            'days' => $this->days($args[0], $args[1]),
            default => throw new UntranslatableExpression("{$n->function}() has no equivalent in MongoDB"),
        };
    }

    private function number(E\Node $n): mixed
    {
        $this->checkNumber($n);

        return $this->expression($n);
    }

    /** An option of a function: a captured value, or a literal. */
    private static function integer(?E\Node $n): mixed
    {
        return match (true) {
            null === $n => null,
            $n instanceof E\Captured => self::mark('value', $n->slot),
            $n instanceof E\Literal => $n->value,
            default => throw new UntranslatableExpression('mb_substr() expects integers'),
        };
    }

    /** @return array<string, mixed> */
    private function mapped(E\Call $n): array
    {
        $place = $this->list($this->member($n->args[0]));

        return ['any' === $n->function ? '$anyElementTrue' : '$allElementsTrue' => [['$map' => [
            'input' => $place->expression(),
            'as' => 'v'.\count($this->variables),
            'in' => $this->inside($place, $n->args[1], fn (E\Node $body) => $this->expression($body)),
        ]]]];
    }

    /** @return array<string, mixed> */
    private function endsWith(E\Node $subject, E\Node $end): array
    {
        $start = ['$subtract' => [['$strLenCP' => '$$text'], ['$strLenCP' => '$$end']]];

        return ['$let' => ['vars' => ['text' => $this->string($subject), 'end' => $this->string($end)], 'in' => ['$and' => [
            ['$gte' => [$start, 0]],
            ['$eq' => [['$substrCP' => ['$$text', ['$max' => [0, $start]], ['$strLenCP' => '$$end']]], '$$end']],
        ]]]];
    }

    /**
     * mb_strpos(): null when the text is not found.
     *
     * @param list<E\Node> $args
     *
     * @return array<string, mixed>
     */
    private function position(array $args): array
    {
        $offset = ($args[2] ?? null) instanceof E\Literal ? $args[2]->value : 0;

        return ['$let' => ['vars' => ['position' => ['$indexOfCP' => [$this->expression($args[0]), $this->string($args[1]), $offset]]], 'in' => ['$cond' => [['$gte' => ['$$position', 0]], '$$position', null]]]];
    }

    /** A date, whatever its time zone. */
    private function instant(E\Node $n): mixed
    {
        if ($n instanceof E\Call && 'setTimezone' === $n->function) {
            return $this->instant($n->args[0]);
        }
        if ($n instanceof E\Call && 'modify' === $n->function) {
            return self::mark('shift', $this->instant($n->args[0]), $n->args[1] instanceof E\Captured ? $n->args[1]->slot : throw new LogicException('modify() has a captured duration'), $this->zone($n->args[0]));
        }
        $type = $this->type($n);
        if (null !== $type && !$type->isDate()) {
            throw new UntranslatableExpression('modify(), setTimezone(), format() and diff() are the ones of a date');
        }

        return $this->expression($n);
    }

    /** The slot of the time zone that setTimezone() gives, null for the one of PHP. */
    private function zone(E\Node $n): ?int
    {
        return match (true) {
            !$n instanceof E\Call => null,
            'setTimezone' === $n->function => $n->args[1] instanceof E\Captured ? $n->args[1]->slot : null,
            default => $this->zone($n->args[0]),
        };
    }

    /**
     * The whole days between two dates in local time, as PHP: 23 or 25 hours count for one day when the time changes.
     *
     * @return array<string, mixed>
     */
    private function days(E\Node $from, E\Node $to): array
    {
        $local = fn (E\Node $n): array => ['$dateFromString' => ['dateString' => ['$dateToString' => ['date' => $this->instant($n), 'format' => '%Y-%m-%dT%H:%M:%S.%L', 'timezone' => self::mark('zone', $this->zone($n))]]]];

        return ['$toInt' => ['$floor' => ['$divide' => [['$abs' => ['$subtract' => [$local($from), $local($to)]]], 86_400_000]]]];
    }

    private static function dateFormat(E\Node $n): string
    {
        $format = $n instanceof E\Literal && \is_string($n->value) ? $n->value : throw new UntranslatableExpression('The pattern of format() must be a literal');
        $pattern = '';
        for ($i = 0, $length = \strlen($format); $i < $length; ++$i) {
            $isEscaped = '\\' === $format[$i] && $i + 1 < $length;
            $letter = $isEscaped ? $format[++$i] : $format[$i];
            $pattern .= match (true) {
                !$isEscaped && isset(self::DATE_LETTERS[$letter]) => self::DATE_LETTERS[$letter],
                !$isEscaped && 1 === preg_match('/[a-z]/i', $letter) => throw new UntranslatableExpression("The letter $letter of format('$format') has no equivalent in MongoDB"),
                '%' === $letter => '%%',
                default => $letter,
            };
        }

        return $pattern;
    }

    /** The type of a value, null when it is not known. */
    public function type(E\Node $n): ?FieldType
    {
        if ($n instanceof E\Member) {
            return $this->place($n)->type;
        }
        if ($n instanceof E\Literal) {
            return null === $n->value ? null : FieldType::value(get_debug_type($n->value), false);
        }
        if ($n instanceof E\Conditional) {
            return self::common($this->type($n->then), $this->type($n->else));
        }
        if ($n instanceof E\Call) {
            return match ($n->function) {
                'length', 'byteLength', 'count' => FieldType::value('int', false),
                'any', 'all', 'in', 'startsWith', 'endsWith', 'contains' => FieldType::value('bool', false),
                'days' => FieldType::value('int'),
                'position' => FieldType::value(Converter::POSITION),
                'sqrt' => FieldType::value('float'),
                'abs' => $this->type($n->args[0]),
                'modify', 'setTimezone' => FieldType::value(\DateTimeImmutable::class),
                default => FieldType::value('string'),
            };
        }
        if (!$n instanceof E\Binary) {
            return $n instanceof E\Not || $n instanceof E\Each ? FieldType::value('bool', false) : null;
        }

        return match ($n->op) {
            Op::Concat => FieldType::value('string'),
            Op::Coalesce => self::common($this->type($n->left)?->required(), $this->type($n->right)),
            Op::Add, Op::Sub, Op::Mul => FieldType::value(match ([$this->type($n->left)?->class, $this->type($n->right)?->class]) {
                ['int', 'int'] => 'int',
                ['int', 'float'], ['float', 'int'], ['float', 'float'] => 'float',
                default => Converter::NUMBER,
            }),
            Op::Div => FieldType::value(Converter::NUMBER),
            Op::Mod => FieldType::value('int'),
            default => FieldType::value('bool', false),
        };
    }

    private static function common(?FieldType $a, ?FieldType $b): ?FieldType
    {
        return null !== $a && null !== $b && $a->kind === $b->kind && $a->class === $b->class && $a->element == $b->element ? ($b->nullable ? $b : $a) : null;
    }

    private function boolean(Place $place): Place
    {
        return 'bool' === $place->type->class ? $place : throw new UntranslatableExpression("\"{$place->path}\" is not a boolean: compare it with a value");
    }

    private function list(Place $place): Place
    {
        return match (true) {
            FieldType::LIST === $place->type->kind => $place,
            'array' === $place->type->class => throw new UntranslatableExpression("\"{$place->path}\" holds free data: give the type of its elements with #[ListOf] to use it in a query"),
            default => throw new UntranslatableExpression("\"{$place->path}\" is not a list"),
        };
    }

    private function member(E\Node $n): Place
    {
        return $n instanceof E\Member ? $this->place($n) : throw new UntranslatableExpression('A function on a list needs a property of the document');
    }

    /** Resolves a member: where its value is stored, and its type. */
    private function place(E\Member $m): Place
    {
        $variable = $this->variables[$m->scope];
        $type = $variable->element ?? new FieldType(FieldType::REFERENCE, ($variable->document ?? throw new LogicException('A variable is a document or an element'))->class, false);
        $fields = $variable->document?->fields;
        $path = null === $fields ? '' : '_id';
        $isOptional = false;
        foreach ($m->path as $i => $property) {
            if (null === $fields) {
                if (FieldType::REFERENCE === $type->kind) {
                    $target = DocumentMetadata::for($type->className());
                    if ($property !== $target->key->property || $i < \count($m->path) - 1) {
                        throw self::otherDocument($target, implode('->', \array_slice($m->path, 0, $i)), $property);
                    }

                    return new Place($variable, $path, new FieldType(FieldType::VALUE, $target->key->type->class, $isOptional || $type->nullable));
                }
                if (FieldType::OBJECT !== $type->kind) {
                    throw new UntranslatableExpression("\"$path\" is a {$type->class}: \$$property cannot be read from it in a query");
                }
                $isOptional = $isOptional || $type->nullable;
                $fields = DocumentMetadata::embedded($type->className());
            }
            $owner = 0 === $i ? $variable->document : null;
            if (isset($owner->referenced[$property])) {
                throw self::otherDocument(DocumentMetadata::for($owner->referenced[$property]['target']), $property, null);
            }
            $field = $fields[$property] ?? throw new UntranslatableExpression('$'.implode('->', \array_slice($m->path, 0, $i + 1)).' is not a property stored in the document');
            $path = 0 === $i || '' === $path ? $field->stored : "$path.{$field->stored}";
            $type = $field->type;
            $fields = null;
        }

        return new Place($variable, $path, $isOptional ? $type->optional() : $type);
    }

    private static function otherDocument(DocumentMetadata $target, string $property, ?string $read): UntranslatableExpression
    {
        $class = new \ReflectionClass($target->class)->getShortName();

        return new UntranslatableExpression(null === $read
            ? "\$$property is stored in other documents, which a condition cannot read: query {$class} first, or load them with include()"
            : "\$$property->$read is stored in another document, which MongoDB would join before it filters. Query it first: in_array(\$$property, \$store->from({$class}::class)->where(fn({$class} \$x) => \$x->$read ...)->toList(), true)");
    }

    private static function isValue(E\Node $n): bool
    {
        return $n instanceof E\Literal || $n instanceof E\Captured;
    }

    /** A value compared with a field. */
    private static function value(E\Node $n, ?FieldType $type): mixed
    {
        if ($n instanceof E\Literal) {
            return $n->value;
        }
        $hint = match (true) {
            null === $type => null,
            FieldType::LIST === $type->kind => 'list',
            $type->isObjectId() => 'id',
            default => null,
        };

        return $n instanceof E\Captured ? self::mark('value', $n->slot, $hint) : throw new LogicException('Not a value');
    }

    /** @return array<string, mixed> */
    private static function mark(string $kind, mixed ...$arguments): array
    {
        while ([] !== $arguments && null === $arguments[array_key_last($arguments)]) {
            array_pop($arguments);
        }

        return [MongoRenderer::MARK => [$kind, ...array_values($arguments)]];
    }
}
