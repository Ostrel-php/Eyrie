<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

/**
 * Writes entities by primary key. Stateless: only the given entities are written.
 *
 * @internal
 */
final readonly class Persister
{
    public function __construct(private Database $db)
    {
    }

    public function insert(object $entity): void
    {
        $meta = Metadata::for($entity::class);
        $row = self::row($entity, $meta);
        $sql = [] === $row
            ? \sprintf('INSERT INTO "%s" DEFAULT VALUES RETURNING "%s"', $meta->table, $meta->idColumn())
            : \sprintf('INSERT INTO "%s" ("%s") VALUES (%s) RETURNING "%s"', $meta->table, implode('", "', array_keys($row)), self::placeholders(\count($row)), $meta->idColumn());
        $id = $this->db->fetchAll($sql, array_values($row))[0][0] ?? throw new \LogicException("INSERT INTO {$meta->table} returned no primary key");
        if (!\array_key_exists($meta->id, Hydrator::values($entity))) {
            Hydrator::assign($entity, $meta->id, Converter::fromDb($id, $meta->fields[$meta->id]['type']));
        }
    }

    /**
     * @param list<string>|null $columns the columns to write, every mapped column when null
     *
     * @return int number of updated rows
     */
    public function update(object $entity, ?array $columns = null): int
    {
        $meta = Metadata::for($entity::class);
        $row = self::row($entity, $meta);
        unset($row[$meta->idColumn()]);
        if (null !== $columns) {
            $row = array_intersect_key($row, array_flip($columns));
        }
        if ([] === $row) {
            return 0;
        }
        $set = implode(', ', array_map(static fn (string $column) => "\"$column\" = ?", array_keys($row)));

        return $this->db->execute(
            \sprintf('UPDATE "%s" SET %s WHERE "%s" = ?', $meta->table, $set, $meta->idColumn()),
            [...array_values($row), self::id($entity)],
        );
    }

    /** @return int number of deleted rows */
    public function delete(object $entity): int
    {
        $meta = Metadata::for($entity::class);

        return $this->db->execute(\sprintf('DELETE FROM "%s" WHERE "%s" = ?', $meta->table, $meta->idColumn()), [self::id($entity)]);
    }

    /**
     * The database values of the initialized fields and many-to-one relations, by column.
     *
     * @return array<string, mixed>
     */
    public static function row(object $entity, Metadata $meta): array
    {
        $values = Hydrator::values($entity);
        $row = [];
        foreach ($meta->fields as $property => $field) {
            if (\array_key_exists($property, $values)) {
                $row[$field['column']] = Converter::toDb($values[$property]);
            }
        }
        foreach ($meta->relations as $property => $relation) {
            if ('many-to-one' === $relation['kind'] && \array_key_exists($property, $values)) {
                $related = $values[$property];
                $row[$relation['column']] = \is_object($related) ? self::id($related) : null;
            }
        }

        return $row;
    }

    public static function id(object $entity): int|string
    {
        $meta = Metadata::for($entity::class);
        $id = Hydrator::values($entity)[$meta->id] ?? null;

        return \is_int($id) || \is_string($id) ? $id : throw new \LogicException("{$meta->class} has no primary key value: insert it first");
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
