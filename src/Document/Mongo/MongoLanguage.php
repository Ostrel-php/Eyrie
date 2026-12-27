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
use Eyrie\Exception\UntranslatableExpression;

/**
 * The closures as conditions and expressions of MongoDB, which MongoRenderer completes with the captured values.
 *
 * @phpstan-type Argument array{'field', array{FieldType::*, string, bool, array<mixed>|null}|null}|array{'slot', int}
 * @phpstan-type Plan array{shape: 'new'|'array'|'scalar', class: class-string|null, args: array<int|string, Argument>}
 * @phpstan-type Compiled array{condition?: mixed, path?: string|null, value?: mixed, fields?: array<string, mixed>, plan?: Plan}
 *
 * @implements Language<Compiled>
 *
 * @internal
 */
final readonly class MongoLanguage implements Language
{
    public function name(): string
    {
        return 'mongodb';
    }

    public function translate(ParsedLambda $lambda, string $purpose, string $class, ?array $results, string $alias): array
    {
        $translator = MongoTranslator::of(DocumentMetadata::for($class));

        return match ($purpose) {
            'where', 'filter' => ['condition' => $translator->predicate($lambda->body)],
            'order' => $translator->order($lambda->body),
            'select' => $translator->select($lambda->body),
            default => throw new UntranslatableExpression("$purpose is not supported by the document mapper"),
        };
    }

    public static function results(array $key, array $result): array
    {
        throw new UntranslatableExpression('groupBy() is not supported by the document mapper');
    }

    public static function valueType(array $compiled): ?string
    {
        $value = $compiled['plan']['args'][0] ?? null;

        return 'field' === ($value[0] ?? null) && \is_array($value[1]) ? $value[1][1] : null;
    }
}
