<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Closure\Language;
use Eyrie\Closure\ParsedLambda;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\ArrayLiteral;
use Eyrie\Expression\Call;
use Eyrie\Expression\GroupKey;
use Eyrie\Expression\Lambda;
use Eyrie\Expression\Member;
use Eyrie\Expression\NewObject;
use Eyrie\Expression\Node;

/**
 * The closures as conditions and expressions of MongoDB, which MongoRenderer completes with the captured values.
 *
 * @phpstan-type Argument array{'field', string, array{FieldType::*, string, bool, array<mixed>|null}|null}|array{'slot', int}|array{'key', string|int|null}
 * @phpstan-type Plan array{shape: 'new'|'array'|'scalar', class: class-string|null, args: array<int|string, Argument>}
 * @phpstan-type Context array<int|string, array{path: string|null, type: array{FieldType::*, string, bool, array<mixed>|null}|null}>
 * @phpstan-type Compiled array{condition?: mixed, before?: mixed, accumulators?: array<string, mixed>, path?: string|null, value?: mixed, fields?: array<string, mixed>, plan?: Plan, set?: array<string, mixed>, paths?: list<non-empty-list<string>>, filters?: array<int, mixed>}
 *
 * @implements Language<Compiled>
 *
 * @internal
 */
final readonly class MongoLanguage implements Language
{
    /** The field that holds an element of a list, next to the ones of its document. */
    public const string ELEMENT = '__element';

    public function name(): string
    {
        return 'mongodb';
    }

    public function translate(ParsedLambda $lambda, string $purpose, string $class, ?array $results, string $alias): array
    {
        /** @var Context|null $context see results() and Selection::elements() */
        $context = $results;
        $translator = MongoTranslator::of(DocumentMetadata::for($class), $context);

        return match ($purpose) {
            'where', 'filter' => ['condition' => $translator->predicate($lambda->body)] + (isset($context[self::ELEMENT]) ? ['before' => $translator->before($lambda->body, $context[self::ELEMENT]['path'])] : []),
            'order' => $translator->order($lambda->body),
            'select' => $translator->select($lambda->body),
            'update' => ['set' => $translator->assignments($lambda->body)],
            'include' => self::include($lambda->body, $class),
            'group' => $translator->group($lambda->body),
        };
    }

    public static function hasDocument(?array $results): bool
    {
        return isset($results[self::ELEMENT]);
    }

    /**
     * The paths of references of include(), or of properties for the key of an upsert, with the conditions of array_filter().
     *
     * @param class-string $class
     *
     * @return array{paths: list<non-empty-list<string>>, filters: array<int, mixed>}
     */
    private static function include(Node $body, string $class): array
    {
        $paths = $filters = [];
        foreach ($body instanceof ArrayLiteral ? array_values($body->items) : [] as $i => $item) {
            [$member, $filter] = $item instanceof Call ? $item->args : [$item, null];
            $path = $paths[] = $member instanceof Member && [] !== $member->path ? $member->path : throw new LogicException('A path is made of properties');
            if ($filter instanceof Lambda) {
                $relation = ['target' => $class, 'many' => false];
                foreach ($path as $property) {
                    $relation = DocumentMetadata::for($relation['target'])->relation($property);
                }
                if (!$relation['many']) {
                    throw new UntranslatableExpression('array_filter() in include() filters a collection: '.implode('->', $path).' is a single document');
                }
                $filters[$i] = MongoTranslator::of(DocumentMetadata::for($relation['target']))->predicate($filter->body);
            }
        }

        return ['paths' => $paths, 'filters' => $filters];
    }

    /**
     * The plan of the results of a groupBy(), whose documents hold the values of the key, `k0`, `k1`..., and the ones of the result.
     *
     * @param Compiled $key
     * @param Compiled $result
     *
     * @return Plan
     */
    public static function grouped(array $key, array $result): array
    {
        $plan = $result['plan'] ?? throw new LogicException('groupBy() has a result');
        $keyPlan = $key['plan'] ?? throw new LogicException('groupBy() has a key');
        if ('new' === $keyPlan['shape'] || [] === $keyPlan['args']) {
            throw new UntranslatableExpression('The key of groupBy() is a value, or an array of values');
        }
        $isArray = 'array' === $keyPlan['shape'];
        $keys = [];
        foreach ($keyPlan['args'] as $name => $value) {
            if ('field' !== $value[0]) {
                throw new UntranslatableExpression('The key of groupBy() must be read from the document');
            }
            if (null !== $value[2] && FieldType::VALUE !== $value[2][0]) {
                throw new UntranslatableExpression('An object or a list cannot be the key of groupBy(): use its properties');
            }
            $keys[$isArray ? $name : ''] = ['field', 'k'.substr($value[1], 1), $value[2]];
        }
        $plan['args'] = array_map(static fn (array $value) => 'key' === $value[0] ? $keys[$value[1] ?? ''] ?? throw GroupKey::unknown($value[1], $isArray ? array_keys($keys) : null) : $value, $plan['args']);

        return $plan;
    }

    /** @return Context */
    public static function elements(array $list): array
    {
        [, $type] = self::value($list);
        $element = null === $type ? null : FieldType::import($type)->element;

        return [self::ELEMENT => ['type' => null === $element ? throw new UntranslatableExpression('elements() needs a list with #[ListOf], such as fn(Order $o) => $o->lines') : $element->export(), 'path' => $list['path'] ?? null]];
    }

    /**
     * The single value of a projection: its field, and its type.
     *
     * @param Compiled $compiled
     *
     * @return array{string, array{FieldType::*, string, bool, array<mixed>|null}|null}
     */
    public static function value(array $compiled): array
    {
        $value = $compiled['plan']['args'][0] ?? null;

        return 'scalar' === ($compiled['plan']['shape'] ?? null) && 'field' === ($value[0] ?? null) ? [$value[1], $value[2]] : throw new UntranslatableExpression('An aggregate or elements() needs a single value of the document, such as fn(Order $o) => $o->total');
    }

    /** @return Context */
    public static function results(array $key, array $result): array
    {
        $plan = self::grouped($key, $result);
        // an argument is read back from the property that the constructor promotes
        $names = 'new' === $plan['shape'] ? NewObject::promoted($plan['class'] ?? throw new LogicException('A projection into an object has no class')) : null;
        $results = [];
        foreach ($plan['args'] as $name => $argument) {
            $name = match (true) {
                'scalar' === $plan['shape'] => '',
                null === $names => $name,
                default => $names[$name] ?? null,
            };
            if (null !== $name && 'field' === $argument[0]) {
                $results[$name] = ['path' => $argument[1], 'type' => $argument[2]];
            }
        }

        return $results;
    }

    public static function valueType(array $compiled): ?string
    {
        return self::value($compiled)[1][1] ?? null;
    }
}
