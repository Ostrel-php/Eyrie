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
use Eyrie\Exception\InvalidArgumentException;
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
 * @phpstan-import-type Context from MongoLanguage
 *
 * @internal
 */
final class MongoTranslator
{
    private const array COMPARISONS = [
        Op::Eq->name => '$eq', Op::Neq->name => '$ne', Op::Lt->name => '$lt', Op::Lte->name => '$lte', Op::Gt->name => '$gt', Op::Gte->name => '$gte',
    ];
    private const array COMPUTATIONS = [Op::Add->name => '$add', Op::Sub->name => '$subtract', Op::Mul->name => '$multiply', Op::Div->name => '$divide', Op::Mod->name => '$mod'];
    /** The comparison with its operands in the other order. */
    private const array REVERSED = ['$lt' => '$gt', '$lte' => '$gte', '$gt' => '$lt', '$gte' => '$lte'];
    private const array SEARCHES = ['startsWith', 'endsWith', 'contains'];
    private const array TRIM = ['trim' => '$trim', 'ltrim' => '$ltrim', 'rtrim' => '$rtrim'];
    /** The letters of format() in `$dateToString`. */
    private const array DATE_LETTERS = [
        'Y' => '%Y', 'm' => '%m', 'd' => '%d', 'H' => '%H', 'i' => '%M', 's' => '%S', 'v' => '%L', 'N' => '%u', 'o' => '%G', 'W' => '%V',
        'F' => '%B', 'M' => '%b',
    ];

    /** @var array<string, mixed> the aggregates of a groupBy(), which `$group` computes */
    private array $accumulators = [];

    /** @param non-empty-list<Variable> $variables the parameters of the closure and of the ones nested in it, outermost first */
    public function __construct(private array $variables)
    {
    }

    /** @param Context|null $context what the closure receives instead of a document: an element of a list, or the result of a group */
    public static function of(DocumentMetadata $document, ?array $context = null): self
    {
        if (null !== $context && !isset($context[MongoLanguage::ELEMENT])) {
            return new self([new Variable(null, null, 0, results: $context)]);
        }
        $root = new Variable($document, null, 0);
        $element = $context[MongoLanguage::ELEMENT]['type'] ?? null;

        return new self(null === $element ? [$root] : [new Variable(null, FieldType::import($element), 0, path: MongoLanguage::ELEMENT), $root]);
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
    private function choice(E\Node $n, \Closure $translate, mixed $true = true, mixed $false = false): ?array
    {
        if (!$n instanceof E\Binary || (Op::And !== $n->op && Op::Or !== $n->op)) {
            return null;
        }
        foreach ([[$n->left, $n->right], [$n->right, $n->left]] as [$local, $other]) {
            if ($local instanceof E\Captured) {
                return Op::Or === $n->op ? self::mark('choose', $local->slot, $true, $translate($other)) : self::mark('choose', $local->slot, $translate($other), $false);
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

            return $place->type->isFree() || FieldType::LIST === $place->type->kind ? throw new NeedsExpression() : self::mark('in', $place->path, $list->slot, FieldType::REFERENCE === $place->type->kind ? $place->type->class : null);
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
        $condition = $this->inside($place->type->element, $closure, fn (E\Node $body, int $inner) => $this->element($body, $inner, 'all' === $n->function));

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
    private function inside(?FieldType $element, E\Node $closure, \Closure $translate): mixed
    {
        $frame = \count($this->variables);
        $around = $this->variables;
        $this->variables[] = new Variable(null, $element, $frame, 'v'.$frame);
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
        $condition = $this->inside($place->type->element, $n->args[1], $this->necessary(...));

        return null === $condition ? null : self::mark('elements', $place->path, $condition);
    }

    /**
     * What a condition on the elements of a list tells of the documents: an index finds the ones that have such an element.
     *
     * @param string|null $path the field of the list, null when it is computed
     *
     * @return array<string, mixed>
     */
    public function before(E\Node $n, ?string $path): array
    {
        // the element is the one of `$elemMatch`, and no longer next to the document
        $translator = new self([new Variable(null, $this->variables[0]->element, 1, 'v1'), new Variable($this->variables[1]->document ?? null, null, 0)]);
        $conditions = [$translator->necessary($n, 0)];
        if (null !== $path) {
            try {
                $element = $translator->element($n, 1, false);
            } catch (NeedsExpression) {
                $element = $translator->necessary($n, 1);
            }
            $conditions[] = null === $element ? null : self::mark('elements', $path, $element);
        }

        return self::mark('and', array_values(array_filter($conditions)));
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
     * @return array{path: ?string, fields: array<string, mixed>, plan: Plan}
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
            if ($item instanceof E\GroupKey) {
                $args[$name] = ['key', $item->name];
                continue;
            }
            $type = $this->type($item);
            if (FieldType::REFERENCE === $type?->kind || FieldType::REFERENCE === $type?->element?->kind && $item !== $n) { // alone, it can be the list of elements()
                throw new UntranslatableExpression('A document cannot be selected in another one: select its key, or load it with include()');
            }
            $field = 'c'.\count($fields);
            $args[$name] = ['field', $field, $type?->export()];
            $fields[$field] = $this->expression($item);
        }

        return ['path' => $n instanceof E\Member ? $this->place($n)->path : null, 'fields' => $fields, 'plan' => [
            'shape' => match (true) {
                $n instanceof E\NewObject => 'new', $n instanceof E\ArrayLiteral => 'array', default => 'scalar',
            },
            'class' => $n instanceof E\NewObject ? $n->class : null,
            'args' => $args,
        ]];
    }

    /**
     * The result of a groupBy(), with the aggregates that it uses.
     *
     * @return array{accumulators: array<string, mixed>, path: ?string, fields: array<string, mixed>, plan: Plan}
     */
    public function group(E\Node $n): array
    {
        $this->variables = [$this->variables[0]]; // the closures of array_map() only receive a row
        $this->accumulators = [];
        $result = $this->select($n);

        return ['accumulators' => $this->accumulators] + $result;
    }

    /** An aggregate of a groupBy(): the field where `$group` writes it. */
    private function accumulator(E\Aggregate $n): string
    {
        $this->type($n); // refuses what cannot be aggregated
        $name = 'a'.\count($this->accumulators);
        $this->accumulators[$name] = null === $n->value ? ['$sum' => 1] : ['$'.$n->function => $this->expression($n->value)];

        return '$'.$name;
    }

    /**
     * The type of an aggregate over a value.
     *
     * @param 'sum'|'avg'|'min'|'max' $function
     */
    public static function aggregated(string $function, ?FieldType $type): ?FieldType
    {
        $needsNumber = 'sum' === $function || 'avg' === $function;
        if (null !== $type && (FieldType::VALUE !== $type->kind || $needsNumber && !$type->isNumber())) {
            throw new UntranslatableExpression(\sprintf('MongoDB cannot compute the %s of a %s', $function, FieldType::VALUE === $type->kind ? $type->class : $type->kind));
        }

        return match ($function) {
            'sum' => FieldType::value($type->class ?? Converter::NUMBER, false),
            'avg' => FieldType::value('float'),
            default => $type,
        };
    }

    /** An expression of an aggregation. */
    public function expression(E\Node $n): mixed
    {
        $choice = $this->choice($n, $this->expression(...), ['$literal' => true], ['$literal' => false]);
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
            $n instanceof E\Aggregate => $this->accumulator($n),
            $n instanceof E\GroupKey => throw new UntranslatableExpression('The key of a group can only be returned as is in the result of groupBy()'),
            $n instanceof E\Subquery => throw new UntranslatableExpression('MongoDB cannot run a query for each document: query the other documents first, then use in_array() with their list'),
            $n instanceof E\DatabaseFunction => throw new UntranslatableExpression("{$n->callable}() is a function of an SQL database"),
            $n instanceof E\ListLiteral => $this->written($n, $this->type($n) ?? throw new UntranslatableExpression('A new list starts from a list of the document: [...$a->tags, $tag]'), 'The list'),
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
            Op::Add, Op::Sub, Op::Mul, Op::Div, Op::Mod => [self::COMPUTATIONS[$n->op->name] => [$left, $right]],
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
            'count' => ['$size' => $this->items($args[0])[0]],
            'filter' => $this->items($n)[0],
            'sum' => ['$sum' => $this->map($n, $this->number(...))],
            'in' => ['$in' => [
                $this->expression($args[0]),
                $args[1] instanceof E\Captured ? ['$literal' => self::mark('list', $args[1]->slot, $args[0] instanceof E\Member && FieldType::REFERENCE === $this->place($args[0])->type->kind ? $this->place($args[0])->type->class : null)] : $this->list($this->member($args[1]))->expression(),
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
        return ['any' === $n->function ? '$anyElementTrue' : '$allElementsTrue' => [$this->map($n, $this->expression(...))]];
    }

    /**
     * What the closure of a function gives for each element of a list.
     *
     * @param \Closure(E\Node): mixed $translate
     *
     * @return array<string, mixed>
     */
    private function map(E\Call $n, \Closure $translate): array
    {
        [$list, $element] = $this->items($n->args[0]);

        return ['$map' => ['input' => $list, 'as' => 'v'.\count($this->variables), 'in' => $this->inside($element, $n->args[1], static fn (E\Node $body) => $translate($body))]];
    }

    /**
     * A list in an expression, with the type of its elements: a property, or what array_filter() keeps of it.
     *
     * @return array{mixed, ?FieldType}
     */
    private function items(E\Node $n): array
    {
        if (!$n instanceof E\Call || 'filter' !== $n->function) {
            $place = $this->list($this->member($n));

            return [$place->expression(), $place->type->element];
        }
        [$list, $element] = $this->items($n->args[0]);

        return [['$filter' => ['input' => $list, 'as' => 'v'.\count($this->variables), 'cond' => $this->inside($element, $n->args[1], fn (E\Node $body) => $this->expression($body))]], $element];
    }

    /**
     * The new values of update(), for the stage `$set`: it computes each one from the document before the update.
     *
     * @return array<string, mixed>
     */
    public function assignments(E\Node $n): array
    {
        if (!$n instanceof E\ArrayLiteral || [] === $n->items) {
            throw new UntranslatableExpression("update() expects an array of new values by property, such as fn(User \$u) => ['age' => \$u->age + 1]");
        }
        $document = $this->variables[0]->document ?? throw new LogicException('update() changes documents');
        $set = [];
        foreach ($n->items as $property => $value) {
            $name = "{$document->class}::\${$property}";
            $field = $document->fields[$property] ?? throw new UntranslatableExpression("update() cannot assign $name: it is not stored in the document");
            if ($field === $document->key) {
                throw new UntranslatableExpression("update() cannot assign $name: the key of a document never changes");
            }
            $set[$field->stored] = $this->assigned($value, $field->type, $name);
        }
        if (null !== $document->version && !isset($n->items[$document->version])) {
            $stored = $document->fields[$document->version]->stored;
            $set[$stored] = ['$add' => ['$'.$stored, 1]]; // the documents loaded before this update are stale
        }

        return $set;
    }

    /** A new value for a field, which is removed when it is null. */
    private function assigned(E\Node $n, FieldType $target, string $name): mixed
    {
        $value = $this->written($n, $target, $name);

        return $target->nullable ? ['$ifNull' => [$value, '$$REMOVE']] : $value;
    }

    /** A value that fits its property: it is refused otherwise, here or once the captured values are known. */
    private function written(E\Node $n, FieldType $target, string $name): mixed
    {
        $write = fn (E\Node $node, ?FieldType $type = null): mixed => $this->written($node, $type ?? $target, $name);
        if ($n instanceof E\Captured) {
            return ['$literal' => self::mark('write', $n->slot, $target->export(), $name)];
        }
        if ($n instanceof E\Literal) {
            try {
                return ['$literal' => DocumentHydrator::write($n->value, $target)];
            } catch (InvalidArgumentException $e) {
                throw new UntranslatableExpression("$name: {$e->getMessage()}", previous: $e);
            }
        }
        if ($n instanceof E\Conditional) {
            return $n->condition instanceof E\Captured
                ? self::mark('choose', $n->condition->slot, $write($n->then), $write($n->else))
                : ['$cond' => [$this->expression($n->condition), $write($n->then), $write($n->else)]];
        }
        if ($n instanceof E\NewObject) {
            return $this->newObject($n, $target, $name);
        }
        if ($n instanceof E\ListLiteral && FieldType::LIST === $target->kind) {
            return ['$concatArrays' => array_map(static fn (array $item): mixed => $item[0] ? $write($item[1], $target->required()) : [$write($item[1], $target->element)], $n->items)];
        }
        if ($n instanceof E\Binary) {
            $isComputed = match ($n->op) {
                Op::Add, Op::Sub, Op::Mul => $target->isNumber(),
                Op::Div => 'float' === $target->class,
                Op::Mod => 'int' === $target->class,
                default => false,
            };
            if ($isComputed) {
                return [self::COMPUTATIONS[$n->op->name] => [$write($n->left), $write($n->right)]];
            }
            if (Op::Coalesce === $n->op) {
                return ['$ifNull' => [$write($n->left, $target->optional()), $write($n->right)]];
            }
            if (Op::Concat === $n->op && \in_array($target->class, ['string', 'mixed'], true)) {
                return ['$concat' => array_map(static fn (E\Node $part): array => ['$toString' => $write($part, FieldType::value('mixed', $target->nullable))], [$n->left, $n->right])];
            }
        }
        $type = $this->type($n);
        if (null !== $type && !self::fits($type, $target)) {
            throw new UntranslatableExpression("$name cannot be given this value: it is a ".(FieldType::VALUE === $type->kind ? $type->class : $type->kind));
        }
        if (null !== $type && $type->nullable && !$target->nullable && FieldType::LIST !== $type->kind) {
            throw new UntranslatableExpression("$name cannot be null, and this value can: give another one with ??");
        }

        return $this->expression($n);
    }

    private static function fits(FieldType $type, FieldType $target): bool
    {
        return match (true) {
            $target->isFree() => 'mixed' === $target->class || FieldType::LIST === $type->kind || 'array' === $type->class,
            $target->kind !== $type->kind => false,
            FieldType::LIST === $type->kind => $type->element == $target->element,
            default => $type->class === $target->class || 'float' === $target->class && $type->isNumber() || $type->isDate() && $target->isDate(),
        };
    }

    /**
     * `new Address($o->shipping->city, $zip)`: the parameters of the constructor are the properties with the same names.
     *
     * @return array<string, mixed>
     */
    private function newObject(E\NewObject $n, FieldType $target, string $name): array
    {
        if (FieldType::OBJECT !== $target->kind || $n->class !== $target->class) {
            throw new UntranslatableExpression("$name cannot be given a new {$n->class}");
        }
        $arguments = [];
        foreach (new \ReflectionClass($n->class)->getConstructor()?->getParameters() ?? [] as $i => $parameter) {
            $argument = $n->args[$i] ?? $n->args[$parameter->name] ?? null;
            if (null !== $argument) {
                $arguments[$parameter->name] = $argument;
            }
        }
        $fields = DocumentMetadata::embedded($n->class);
        if (\count($arguments) !== \count($n->args) || [] !== array_diff_key($fields, $arguments) || [] !== array_diff_key($arguments, $fields)) {
            throw new UntranslatableExpression(\sprintf('update() needs new %s() with every argument, and parameters that have the names of its properties: %s', new \ReflectionClass($n->class)->getShortName(), implode(', ', array_keys($fields))));
        }
        $object = [];
        foreach ($fields as $property => $field) {
            $object[$field->stored] = $this->assigned($arguments[$property], $field->type, "{$n->class}::\${$property}");
        }

        return ['$mergeObjects' => [$object]]; // `$set` alone would keep the other fields of the object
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
        if ($n instanceof E\Aggregate) {
            return 'count' === $n->function ? FieldType::value('int', false) : self::aggregated($n->function, null === $n->value ? null : $this->type($n->value));
        }
        if ($n instanceof E\Conditional) {
            return self::common($this->type($n->then), $this->type($n->else));
        }
        if ($n instanceof E\ListLiteral) {
            $list = array_find($n->items, static fn (array $item) => $item[0] && !$item[1] instanceof E\Captured);

            return null === $list ? null : $this->type($list[1])?->required();
        }
        if ($n instanceof E\Call) {
            $isNullable = $this->type($n->args[0])->nullable ?? true;

            return match ($n->function) {
                'length', 'byteLength', 'count' => FieldType::value('int', false),
                'any', 'all', 'in', 'startsWith', 'endsWith', 'contains' => FieldType::value('bool', false),
                'filter' => new FieldType(FieldType::LIST, 'array', false, $this->items($n)[1]),
                'sum' => 'int' === $this->inside($this->items($n->args[0])[1], $n->args[1], fn (E\Node $body) => $this->type($body)?->class) ? FieldType::value('int', false) : FieldType::value(Converter::NUMBER, false),
                'days' => FieldType::value('int'),
                'position' => FieldType::value(Converter::POSITION),
                'sqrt' => FieldType::value('float', $isNullable),
                'abs' => $this->type($n->args[0]),
                'modify', 'setTimezone' => FieldType::value(\DateTimeImmutable::class, $isNullable),
                default => FieldType::value('string', $isNullable),
            };
        }
        if (!$n instanceof E\Binary) {
            return $n instanceof E\Not || $n instanceof E\Each ? FieldType::value('bool', false) : null;
        }

        $isNullable = ($this->type($n->left)->nullable ?? true) || ($this->type($n->right)->nullable ?? true);

        return match ($n->op) {
            Op::Concat => FieldType::value('string', $isNullable),
            Op::Coalesce => self::common($this->type($n->left)?->required(), $this->type($n->right)),
            Op::Add, Op::Sub, Op::Mul => FieldType::value(match ([$this->type($n->left)?->class, $this->type($n->right)?->class]) {
                ['int', 'int'] => 'int',
                ['int', 'float'], ['float', 'int'], ['float', 'float'] => 'float',
                default => Converter::NUMBER,
            }, $isNullable),
            Op::Div => FieldType::value(Converter::NUMBER, $isNullable),
            Op::Mod => FieldType::value('int', $isNullable),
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
        $fields = $variable->document?->fields;
        $path = null === $fields ? $variable->path : '_id';
        $steps = $m->path;
        if (null !== $variable->results) {
            $name = array_shift($steps) ?? '';
            $result = $variable->results[$name] ?? throw new UntranslatableExpression(('' === $name ? 'This result' : $name).' is not computed by the server in the result of groupBy(): only the values given to the keys of an array, or to the promoted parameters of a constructor, can be used after it');
            $path = $result['path'] ?? '';
            $type = null === $result['type'] ? FieldType::value('mixed') : FieldType::import($result['type']);
        } else {
            $type = $variable->element ?? new FieldType(FieldType::REFERENCE, ($variable->document ?? throw new LogicException('A variable is a document, an element or a result'))->class, false);
        }
        $isOptional = false;
        foreach ($steps as $i => $property) {
            if (null === $fields) {
                if (FieldType::REFERENCE === $type->kind) {
                    $target = DocumentMetadata::for($type->className());
                    if ($property !== $target->key->property || $i < \count($steps) - 1) {
                        throw self::otherDocument($target, implode('->', \array_slice($steps, 0, $i)), $property);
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
            $field = $fields[$property] ?? throw new UntranslatableExpression('$'.implode('->', \array_slice($steps, 0, $i + 1)).' is not a property stored in the document');
            $path = null !== $owner || '' === $path ? $field->stored : "$path.{$field->stored}";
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
