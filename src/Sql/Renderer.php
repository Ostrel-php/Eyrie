<?php

declare(strict_types=1);

namespace Eyrie\Sql;

use Eyrie\Mapping\Converter;

/** Renders compiled parts into SQL and positional parameters. Hot path: keep it minimal. */
final class Renderer
{
    /**
     * @param list<string|array<mixed>> $parts
     * @param list<mixed> $slots captured values
     * @param list<mixed> $params
     */
    public static function render(array $parts, array $slots, string &$sql, array &$params): void
    {
        foreach ($parts as $part) {
            if (\is_string($part)) {
                $sql .= $part;
                continue;
            }
            $value = Converter::toDb($slots[$part[1]]);
            switch ($part[0]) {
                case 'p':
                    $sql .= '?';
                    $params[] = match ($part[2]) {
                        null => $value,
                        // PostgreSQL: backslash is the default LIKE escape character
                        'prefix' => addcslashes((string) $value, '%_\\') . '%',
                        'suffix' => '%' . addcslashes((string) $value, '%_\\'),
                        'contains' => '%' . addcslashes((string) $value, '%_\\') . '%',
                    };
                    break;
                case 'eq':
                    [, , $left, $negated, $compensate] = $part;
                    $sql .= '(';
                    self::render($left, $slots, $sql, $params);
                    if ($value === null) {
                        $sql .= $negated ? ' IS NOT NULL)' : ' IS NULL)';
                        break;
                    }
                    $sql .= $negated ? ' <> ?' : ' = ?';
                    $params[] = $value;
                    if ($compensate) {
                        $sql .= ' OR ';
                        self::render($left, $slots, $sql, $params);
                        $sql .= ' IS NULL';
                    }
                    $sql .= ')';
                    break;
                case 'in':
                    $values = array_values(array_map(Converter::toDb(...), (array) $slots[$part[1]]));
                    if ($values === []) {
                        $sql .= '1 = 0'; // `x IN ()` is invalid; NOT(1 = 0) stays correct for !in_array
                        break;
                    }
                    $sql .= '(';
                    self::render($part[2], $slots, $sql, $params);
                    $sql .= ' IN (' . implode(', ', array_fill(0, \count($values), '?')) . '))';
                    array_push($params, ...$values);
                    break;
            }
        }
    }
}
