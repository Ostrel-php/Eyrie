<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Gives the type of the expressions of a project to Types, by their position in the file.
 *
 * @internal
 *
 * @implements Collector<Expr, array{int, int, list<string>, list<string>, int, list<string>}>
 */
final class TypeCollector implements Collector
{
    public const int NULLABLE = 1;
    /** Neither an object, nor of an unknown type. */
    public const int SCALAR = 2;
    public const int LIST = 4;
    public const int STRING = 8;

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Expr\ConstFetch || $node instanceof Expr\ArrowFunction || $node instanceof Expr\Closure || -1 === $node->getStartFilePos()) {
            return null;
        }
        $full = $scope->getType($node);
        $type = TypeCombinator::removeNull($full);
        $value = $type->isIterable()->yes() || $type->isArray()->maybe() ? $type->getIterableValueType() : null;
        $strings = $node instanceof Node\Scalar\String_ ? [] : array_map(static fn (Type $string) => (string) $string->getValue(), $type->getConstantStrings());
        $flags = ($full->isNull()->no() ? 0 : self::NULLABLE)
            | ($type->isObject()->no() && (null === $value || $value->isObject()->no()) ? self::SCALAR : 0)
            | ($type->isArray()->yes() ? self::LIST : 0)
            | ($type->isString()->yes() ? self::STRING : 0);
        $facts = [$type->getObjectClassNames(), $value?->getObjectClassNames() ?? [], $flags, $strings];

        return [[], [], 0, []] === $facts ? null : [$node->getStartFilePos(), $node->getEndFilePos(), ...$facts];
    }
}
