<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\EntityManagerInterface;
use Eyrie\Bridge\Doctrine\ParameterType;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;

/**
 * The types of the expressions of a project, as PHPStan found them: see TypeCollector.
 *
 * @phpstan-type Facts array{classes: list<string>, values: list<string>, flags: int, strings: list<string>}
 *
 * @internal
 */
final class Types
{
    /** @param array<string, array<string, Facts>> $facts by file, then by position */
    private function __construct(private array $facts)
    {
    }

    /** @param array<string, list<array{int, int, list<string>, list<string>, int, list<string>}>> $collected by file */
    public static function of(array $collected): self
    {
        $facts = [];
        foreach ($collected as $file => $expressions) {
            // the file of a trait is followed by the class that uses it
            $file = explode(' (in context', $file)[0];
            foreach ($expressions as [$start, $end, $classes, $values, $flags, $strings]) {
                $known = $facts[$file]["$start:$end"] ?? null;
                $facts[$file]["$start:$end"] = null === $known ? ['classes' => $classes, 'values' => $values, 'flags' => $flags, 'strings' => $strings] : [
                    'classes' => array_values(array_unique([...$known['classes'], ...$classes])),
                    'values' => array_values(array_unique([...$known['values'], ...$values])),
                    'flags' => ($known['flags'] | $flags) & TypeCollector::NULLABLE | $known['flags'] & $flags,
                    'strings' => $known['strings'] === $strings ? $strings : [],
                ];
            }
        }

        return new self($facts);
    }

    /**
     * Adds the class of an expression that PHPStan does not know, such as the result of a query.
     *
     * @param list<string> $classes
     * @param list<string> $values
     */
    public function learn(Expr $expr, array $classes, array $values = []): void
    {
        $file = $expr->getAttribute(Source::FILE);
        $facts = $this->facts($expr);
        if (\is_string($file) && [] === ($facts['classes'] ?? []) && [] === ($facts['values'] ?? []) && 0 === (($facts['flags'] ?? 0) & (TypeCollector::SCALAR | TypeCollector::LIST))) {
            $this->facts[$file][$expr->getStartFilePos().':'.$expr->getEndFilePos()] = ['classes' => $classes, 'values' => $values, 'flags' => $facts['flags'] ?? TypeCollector::NULLABLE, 'strings' => []];
        }
    }

    /** @return Facts|null */
    private function facts(Expr $expr): ?array
    {
        $file = $expr->getAttribute(Source::FILE);

        return \is_string($file) ? $this->facts[$file][$expr->getStartFilePos().':'.$expr->getEndFilePos()] ?? null : null;
    }

    /** @return list<string> the classes that an expression can have */
    public function classes(Expr $expr): array
    {
        return $this->facts($expr)['classes'] ?? [];
    }

    /** @return list<string> the classes of the values of an array or of a collection */
    public function values(Expr $expr): array
    {
        return $this->facts($expr)['values'] ?? [];
    }

    /** @param string ...$classes names of classes, which may not be installed */
    public function is(Expr $expr, string ...$classes): bool
    {
        $found = $this->classes($expr);

        return [] !== $found && array_all($found, static fn (string $class) => array_any($classes, static fn (string $expected) => is_a($class, $expected, true)));
    }

    public function isNullable(Expr $expr): bool
    {
        $facts = $this->facts($expr);

        return null === $facts || 0 !== ($facts['flags'] & TypeCollector::NULLABLE);
    }

    public function isList(Expr $expr): bool
    {
        return 0 !== (($this->facts($expr)['flags'] ?? 0) & TypeCollector::LIST);
    }

    public function isKnown(Expr $expr): bool
    {
        $facts = $this->facts($expr);

        return null !== $facts && ([] !== $facts['classes'] || 0 !== ($facts['flags'] & TypeCollector::SCALAR));
    }

    public function isString(Expr $expr): bool
    {
        return 0 !== (($this->facts($expr)['flags'] ?? 0) & TypeCollector::STRING);
    }

    /** The value of a constant text, such as a concatenation of literals and class names. */
    public function text(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }
        $strings = $this->facts($expr)['strings'] ?? [];

        return 1 === \count($strings) && !$this->isNullable($expr) ? $strings[0] : null;
    }

    public function parameter(Expr $expr, EntityManagerInterface $doctrine): ParameterType
    {
        $facts = $this->facts($expr);
        $classes = [...$facts['classes'] ?? [], ...$facts['values'] ?? []];

        return match (true) {
            null === $facts => ParameterType::Unknown,
            [] === $classes => 0 !== ($facts['flags'] & TypeCollector::SCALAR) ? ParameterType::Scalar : ParameterType::Unknown,
            array_all($classes, static fn (string $class) => enum_exists($class)) => ParameterType::Enum,
            array_all($classes, static fn (string $class) => class_exists($class) && !$doctrine->getMetadataFactory()->isTransient($class)) => ParameterType::Entity,
            array_any($classes, static fn (string $class) => interface_exists($class)) && !array_all($classes, static fn (string $class) => is_a($class, \DateTimeInterface::class, true)) => ParameterType::Unknown,
            default => ParameterType::Scalar,
        };
    }
}
