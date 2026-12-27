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
use Eyrie\Mapping\SqlFunction;

/**
 * Expression tree -> SQL of SQLite, which calls the functions of PHP registered by Sqlite::connect().
 *
 * @phpstan-import-type Parts from SqlTranslator
 *
 * @internal
 */
final class SqliteTranslator extends SqlTranslator
{
    protected function native(E\Call $n): array
    {
        $subject = $this->expression($n->args[0]);

        return match ($n->function) {
            'startsWith' => self::merge('(INSTR(', $subject, ', ', $this->text($n), ') = 1)'),
            'contains' => self::merge('(INSTR(', $subject, ', ', $this->text($n), ') > 0)'),
            'endsWith' => self::merge('eyrie_ends_with(', $subject, ', ', $this->text($n), ')'),
            'length' => self::merge('LENGTH(', $subject, ')'),
            'byteLength' => self::merge('LENGTH(CAST(', $subject, ' AS BLOB))'),
            'abs' => self::merge('ABS(', $subject, ')'),
            'asciiLower', 'asciiUpper' => self::merge('eyrie_'.('asciiLower' === $n->function ? 'lower' : 'upper').'(', $this->arguments($n->args), ')'),
            'lower', 'upper', 'sqrt', 'trim', 'ltrim', 'rtrim', 'substring', 'position' => self::merge('eyrie_'.$n->function.'(', $this->arguments($n->args), ')'),
            'modify', 'setTimezone', 'format', 'days' => $this->dateCall($n),
            default => throw new UntranslatableExpression("Unknown function: {$n->function}"),
        };
    }

    /** The pattern of format(), with the letters that PostgreSQL knows too: a closure is accepted on both databases. */
    private static function pattern(E\Node $argument): string
    {
        $pattern = $argument instanceof E\Literal && \is_string($argument->value) ? $argument->value : throw new UntranslatableExpression('The pattern of format() must be a literal');
        DateFormat::toChar($pattern);

        return $pattern;
    }

    /** @return Parts */
    private function text(E\Call $n): array
    {
        $value = $n->args[1] ?? throw new UntranslatableExpression("{$n->function}() needs a text");

        return $value instanceof E\Captured ? [['p', $value->slot, 'text']] : $this->expression($value);
    }

    /**
     * @param list<E\Node> $arguments
     *
     * @return Parts
     */
    private function arguments(array $arguments): array
    {
        $parts = [];
        foreach ($arguments as $argument) {
            $parts = self::merge($parts, [] === $parts ? '' : ', ', $this->expression($argument));
        }

        return $parts;
    }

    /** @return Parts */
    private function dateCall(E\Call $n): array
    {
        $this->checkDate($n->args[0]);
        $argument = $n->args[1] ?? throw new UntranslatableExpression("{$n->function}() needs an argument");
        $date = $this->expression($n->args[0]);

        return match ($n->function) {
            // the same instant: only format() reads its time zone
            'setTimezone' => $date,
            'modify' => self::merge('eyrie_modify(', $date, ', ', $argument instanceof E\Captured ? [['p', $argument->slot, 'duration']] : throw new UntranslatableExpression('modify() needs a duration'), ', ', $this->zone($n->args[0]), ')'),
            'format' => self::merge('eyrie_format(', $date, ", '".str_replace("'", "''", self::pattern($argument))."', ", $this->zone($n->args[0]), ')'),
            default => self::merge('eyrie_days(', $date, ', ', $this->expression($argument), ', ', $this->zone($n->args[0]), ', ', $this->zone($argument), ')'),
        };
    }

    /**
     * The time zone of a date: the one of PHP, unless setTimezone() gave another.
     *
     * @return Parts
     */
    private function zone(E\Node $n): array
    {
        $argument = $n instanceof E\Call ? $n->args[1] ?? null : null;
        if ($n instanceof E\Call && 'modify' === $n->function) {
            return $this->zone($n->args[0]);
        }

        return [['zone', $n instanceof E\Call && 'setTimezone' === $n->function && $argument instanceof E\Captured ? $argument->slot : null]];
    }

    protected function concat(E\Node $n): array
    {
        return match (true) {
            $n instanceof E\Captured => [['p', $n->slot, 'concat']],
            // PHP writes 2.0 as 2
            'float' === $this->type($n) => self::merge('eyrie_text(', $this->expression($n), ')'),
            default => $this->expression($n),
        };
    }

    protected function comparable(E\Node $left, E\Node $right): array
    {
        $sides = parent::comparable($left, $right);
        if ($left instanceof E\Captured || $right instanceof E\Captured || !$this->isDate($left) || !$this->isDate($right) || $this->localType($left) === $this->localType($right)) {
            return $sides;
        }

        return array_map(static fn (array $side) => self::merge('eyrie_date(', $side, ')'), $sides);
    }

    protected function assigned(E\Node $value, ?string $sqlType): array
    {
        $parts = parent::assigned($value, $sqlType);

        return $value instanceof E\Captured || !$this->isDate($value) || $this->localType($value) === self::zoneless($sqlType)
            ? $parts
            : self::merge('eyrie_date(', $parts, null === self::zoneless($sqlType) ? ')' : ", '".self::zoneless($sqlType)."')");
    }

    protected function databaseFunction(E\DatabaseFunction $n): array
    {
        return self::merge("eyrie_call('{$n->callable}'", ...[...array_map(fn (E\Node $argument) => self::merge(', ', $this->expression($argument)), $n->args), ')']);
    }

    /** The function or static method with #[SqlFunction] that has a name, null for any other one. */
    public static function callable(string $name): \ReflectionMethod|\ReflectionFunction|null
    {
        [$class, $method] = str_contains($name, '::') ? explode('::', $name, 2) : ['', ''];
        $function = match (true) {
            '' === $class => \function_exists($name) ? new \ReflectionFunction($name) : null,
            default => method_exists($class, $method) && new \ReflectionMethod($class, $method)->isStatic() ? new \ReflectionMethod($class, $method) : null,
        };

        return null === $function || [] === $function->getAttributes(SqlFunction::class) ? null : $function;
    }
}
