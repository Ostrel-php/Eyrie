<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Closure\Language;
use Eyrie\Closure\ParsedLambda;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\ArrayLiteral;
use Eyrie\Expression\Call;
use Eyrie\Expression\Lambda;
use Eyrie\Expression\Member;
use Eyrie\Mapping\Metadata;

/**
 * The closures as SQL, in the dialect of a database.
 *
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type Plan from SqlTranslator
 *
 * @phpstan-type Compiled array{parts: Parts, plan?: Plan, joins: list<string>, entities?: list<class-string>, inner?: list<class-string>, joined?: array<string, class-string>, paths?: list<list<string>>, filters?: array<int, array{parts: Parts, joins: list<string>, joined: array<string, class-string>, required: list<string>}>, required?: list<string>, nullable?: bool}
 *
 * @implements Language<Compiled>
 *
 * @internal
 */
final readonly class SqlLanguage implements Language
{
    public function __construct(private Dialect $dialect)
    {
    }

    public function name(): string
    {
        return $this->dialect->driver();
    }

    public function translate(ParsedLambda $lambda, string $purpose, string $class, ?array $results, string $alias): array
    {
        if ('include' === $purpose) {
            return $this->include($lambda, $class);
        }
        /** @var array<int|string, array{sql: string, type: ?string}>|null $results given by results() */
        $translator = $this->dialect->translator($results ?? Metadata::for($class), $alias, 'filter' !== $purpose);
        $sql = match ($purpose) {
            'select', 'group' => $translator->select($lambda->body),
            'update' => ['parts' => $translator->assignments($lambda->body)],
            'where', 'filter' => ['parts' => $translator->predicate($lambda->body)],
            default => ['parts' => $translator->expression($lambda->body), 'nullable' => $translator->nullable($lambda->body)],
        };

        return $sql + ['joins' => $translator->joins(), 'entities' => $translator->reached(), 'inner' => $translator->inner(), 'joined' => $translator->joined(), 'required' => $translator->required()];
    }

    public static function hasDocument(?array $results): bool
    {
        return false;
    }

    public static function elements(array $list): array
    {
        throw new UntranslatableExpression('elements() reads the list of a document (Eyrie\Document): query the entities of the collection');
    }

    /** @return array<int|string, array{sql: string, type: ?string}> */
    public static function results(array $key, array $result): array
    {
        return SqlTranslator::results(SqlTranslator::grouped(
            $result['plan'] ?? throw new LogicException('A projection has a plan'),
            $key['plan'] ?? throw new LogicException('A projection has a plan'),
        ));
    }

    public static function valueType(array $compiled): ?string
    {
        $value = $compiled['plan']['args'][0] ?? null;

        return match ($value[0] ?? null) {
            'c' => $value[2],
            'o' => throw new UntranslatableExpression('A value object of several columns cannot be aggregated: use one of its properties'),
            default => null,
        };
    }

    /**
     * The relations are resolved by Query, which also loads them.
     *
     * @param class-string $class
     *
     * @return Compiled
     */
    private function include(ParsedLambda $lambda, string $class): array
    {
        $paths = $filters = $reached = $inner = [];
        foreach ($lambda->body instanceof ArrayLiteral ? array_values($lambda->body->items) : [] as $i => $item) {
            [$member, $filter] = $item instanceof Call ? $item->args : [$item, null];
            $path = $member instanceof Member ? $member->path : throw new LogicException('include() is parsed into members');
            $paths[] = $path;
            self::checkCollection($class, $path);
            if ($filter instanceof Lambda) {
                $translator = $this->dialect->translator(Metadata::for(self::collection($class, $path)));
                $filters[$i] = ['parts' => $translator->predicate($filter->body), 'joins' => $translator->joins(), 'joined' => $translator->joined(), 'required' => $translator->required()];
                $reached = [...$reached, ...$translator->reached()];
                $inner = [...$inner, ...$translator->inner()];
            }
        }

        return ['parts' => [], 'joins' => [], 'paths' => $paths, 'filters' => $filters, 'entities' => array_values(array_unique($reached)), 'inner' => array_values(array_unique($inner))];
    }

    /**
     * Reports a wrong order or key of an included collection, before it runs.
     *
     * @param class-string $class
     * @param list<string> $path
     */
    private static function checkCollection(string $class, array $path): void
    {
        foreach ($path as $property) {
            $meta = Metadata::for($class);
            if (!isset($meta->relations[$property])) {
                return; // reported by the query, or the key of an upsert()
            }
            $meta->checkCollection($property);
            $class = $meta->relation($property)['target'];
        }
    }

    /**
     * The entity of a collection, from a path of relations.
     *
     * @param class-string $class
     * @param list<string> $path
     *
     * @return class-string
     */
    private static function collection(string $class, array $path): string
    {
        $kind = '';
        foreach ($path as $property) {
            ['target' => $class, 'kind' => $kind] = Metadata::for($class)->relation($property);
        }

        return \in_array($kind, ['one-to-many', 'many-to-many'], true) ? $class : throw new UntranslatableExpression('array_filter() in include() filters a collection: '.implode('->', $path).' is a single entity');
    }
}
