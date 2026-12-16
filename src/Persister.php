<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\StaleEntityException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;

/**
 * Writes entities by primary key. Stateless: only the given entities are written.
 *
 * @phpstan-import-type ManyToManyRelation from Metadata
 *
 * @internal
 */
final readonly class Persister
{
    /** PostgreSQL numbers the parameters of a statement with 16 bits. */
    private const int MAX_PARAMETERS = 65_535;

    public function __construct(private Database $db)
    {
    }

    /**
     * Inserts entities, with one statement for the consecutive ones of the same class that write the same columns.
     *
     * @param array<object> $entities
     */
    public function insert(array $entities): void
    {
        $batch = $columns = [];
        $meta = null;
        foreach ($entities as $entity) {
            // the foreign key of an entity needs the primary key of a related one, assigned when its batch is inserted
            if (null !== $meta && ($meta->class !== $entity::class || self::dependsOn($entity, $meta, $batch))) {
                $this->insertBatch($meta, $columns, $batch);
                $batch = [];
            }
            $meta = Metadata::for($entity::class);
            if (null !== $meta->version && !\array_key_exists($meta->version, Hydrator::values($entity))) {
                Hydrator::assign($entity, $meta->version, 1);
            }
            $row = self::row($entity, $meta);
            if ([] !== $batch && ([] === $row || array_keys($row) !== $columns || (\count($batch) + 1) * \count($row) > self::MAX_PARAMETERS)) {
                $this->insertBatch($meta, $columns, $batch);
                $batch = [];
            }
            $columns = array_keys($row);
            $batch[spl_object_id($entity)] = [$entity, $row];
        }
        if (null !== $meta) {
            $this->insertBatch($meta, $columns, $batch);
        }
    }

    /**
     * @param list<string>                                          $columns
     * @param array<int, array{0: object, 1: array<string, mixed>}> $batch
     */
    private function insertBatch(Metadata $meta, array $columns, array $batch): void
    {
        $values = '('.self::placeholders(\count($columns)).')';
        $keys = array_values(array_diff($meta->keys, array_keys($meta->relations)));
        $returned = [...$keys, ...$meta->generated];
        $sql = [] === $columns
            ? \sprintf('INSERT INTO "%s" DEFAULT VALUES', $meta->table)
            : \sprintf('INSERT INTO "%s" ("%s") VALUES %s', $meta->table, implode('", "', $columns), implode(', ', array_fill(0, \count($batch), $values)));
        $params = [];
        foreach ($batch as [, $row]) {
            array_push($params, ...array_values($row));
        }
        if ([] === $returned) {
            $this->db->execute($sql, $params);

            return;
        }
        // PostgreSQL returns the rows of INSERT ... VALUES in the order of the values
        $rows = $this->db->fetchAll($sql.' RETURNING '.self::returning($returned, $meta), $params);
        foreach (array_values($batch) as $i => [$entity]) {
            $row = $rows[$i] ?? throw new \LogicException("INSERT INTO {$meta->table} returned no primary key");
            self::assign($entity, $meta, \array_slice($row, \count($keys)));
            foreach ($keys as $k => $property) {
                if (!\array_key_exists($property, Hydrator::values($entity))) {
                    Hydrator::assign($entity, $property, Converter::fromDb($row[$k], $meta->fields[$property]['type']));
                }
            }
        }
    }

    /** @param array<int, array{0: object, 1: array<string, mixed>}> $batch by object id */
    private static function dependsOn(object $entity, Metadata $meta, array $batch): bool
    {
        if (isset($batch[spl_object_id($entity)])) {
            return true;
        }
        $values = Hydrator::values($entity);
        foreach ($meta->relations as $property => $relation) {
            $related = 'many-to-one' === $relation['kind'] ? $values[$property] ?? null : null;
            if (\is_object($related) && isset($batch[spl_object_id($related)])) {
                return true;
            }
        }

        return false;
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
        $row = array_diff_key($row, array_flip($meta->keyColumns()));
        if (null !== $columns) {
            $row = array_intersect_key($row, array_flip($columns));
        }
        $version = self::version($entity, $meta);
        if (null !== $version) {
            unset($row[$version['column']]);
        }
        if ([] === $row) {
            return 0;
        }
        if (null !== $version) {
            $row[$version['column']] = $version['value'] + 1;
        }
        $set = implode(', ', array_map(static fn (string $column) => "\"$column\" = ?", array_keys($row)));
        [$where, $params] = self::identity($entity, $meta, $version);
        $sql = \sprintf('UPDATE "%s" SET %s WHERE %s', $meta->table, $set, $where);
        $params = [...array_values($row), ...$params];
        if ([] === $meta->generated) {
            $updated = $this->db->execute($sql, $params);
        } else {
            $rows = $this->db->fetchAll($sql.' RETURNING '.self::returning($meta->generated, $meta), $params);
            $updated = \count($rows);
            self::assign($entity, $meta, $rows[0] ?? []);
        }
        if (null !== $version) {
            if (0 === $updated) {
                throw new StaleEntityException($entity, implode(', ', self::key($entity, $meta)));
            }
            Hydrator::assign($entity, $version['property'], $version['value'] + 1);
        }

        return $updated;
    }

    /** @return int number of deleted rows */
    public function delete(object $entity): int
    {
        $meta = Metadata::for($entity::class);
        $version = self::version($entity, $meta);
        [$where, $params] = self::identity($entity, $meta, $version);
        $deleted = $this->db->execute(\sprintf('DELETE FROM "%s" WHERE %s', $meta->table, $where), $params);

        return 0 < $deleted || null === $version ? $deleted : throw new StaleEntityException($entity, implode(', ', self::key($entity, $meta)));
    }

    /**
     * Adds rows to the table of a many-to-many relation. A link that exists already is kept, when the table has a unique constraint.
     *
     * @param ManyToManyRelation $relation
     * @param array<object>      $targets
     *
     * @return int number of added links
     */
    public function link(object $entity, array $relation, array $targets): int
    {
        $id = self::id($entity);
        $added = 0;
        foreach (array_chunk($targets, intdiv(self::MAX_PARAMETERS, 2)) as $chunk) {
            $params = [];
            foreach ($chunk as $target) {
                array_push($params, $id, self::target($target, $relation));
            }
            $added += $this->db->execute(\sprintf(
                'INSERT INTO "%s" ("%s", "%s") VALUES %s ON CONFLICT DO NOTHING',
                $relation['table'], $relation['column'], $relation['targetColumn'], implode(', ', array_fill(0, \count($chunk), '(?, ?)')),
            ), $params);
        }

        return $added;
    }

    /**
     * @param ManyToManyRelation $relation
     * @param array<object>      $targets
     *
     * @return int number of removed links
     */
    public function unlink(object $entity, array $relation, array $targets): int
    {
        return $this->db->execute(
            \sprintf('DELETE FROM "%s" WHERE "%s" = ? AND "%s" = ANY(?)', $relation['table'], $relation['column'], $relation['targetColumn']),
            [self::id($entity), Converter::toArray(array_map(static fn (object $target) => self::target($target, $relation), $targets))],
        );
    }

    /** @param ManyToManyRelation $relation */
    private static function target(object $entity, array $relation): int|string
    {
        return $entity instanceof $relation['target'] ? self::id($entity) : throw new \InvalidArgumentException(\sprintf('Expected a %s, %s given', $relation['target'], $entity::class));
    }

    /**
     * The version of an entity, null when its class has none.
     *
     * @return array{property: string, column: string, value: int}|null
     */
    private static function version(object $entity, Metadata $meta): ?array
    {
        if (null === $meta->version) {
            return null;
        }
        $value = Hydrator::values($entity)[$meta->version] ?? null;

        return [
            'property' => $meta->version,
            'column' => $meta->fields[$meta->version]['column'],
            'value' => \is_int($value) ? $value : throw new \LogicException("{$meta->class} has no version: load or insert it first"),
        ];
    }

    /**
     * The condition matching the row of an entity, in the version that was loaded.
     *
     * @param array{property: string, column: string, value: int}|null $version
     *
     * @return array{string, list<int|string>}
     */
    private static function identity(object $entity, Metadata $meta, ?array $version): array
    {
        $where = implode(' AND ', array_map(static fn (string $column) => "\"$column\" = ?", $meta->keyColumns()));
        $key = self::key($entity, $meta);

        return null === $version ? [$where, $key] : [$where.\sprintf(' AND "%s" = ?', $version['column']), [...$key, $version['value']]];
    }

    /** @return non-empty-list<int|string> the values of the primary key, in the order of its columns */
    private static function key(object $entity, Metadata $meta): array
    {
        return array_map(static function (string $property) use ($entity, $meta): int|string {
            $value = Hydrator::read($entity, $property);
            $value = \is_object($value) && isset($meta->relations[$property]) ? self::id($value) : Converter::toDb($value);

            return \is_int($value) || \is_string($value) ? $value : throw new \LogicException("{$meta->class} has no primary key value: insert it first");
        }, $meta->keys);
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
            if (\array_key_exists($property, $values) && !\in_array($property, $meta->generated, true)) {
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
        $id = Converter::toDb(Hydrator::read($entity, $meta->id)); // the other properties of a reference cannot be read

        return \is_int($id) || \is_string($id) ? $id : throw new \LogicException("{$meta->class} has no primary key value: insert it first");
    }

    /** @param list<string> $properties */
    private static function returning(array $properties, Metadata $meta): string
    {
        return implode(', ', array_map(static fn (string $property) => '"'.$meta->fields[$property]['column'].'"', $properties));
    }

    /**
     * Gives an entity the values that the database computed.
     *
     * @param list<int|float|string|bool|null> $values in the order of Metadata::$generated
     */
    private static function assign(object $entity, Metadata $meta, array $values): void
    {
        foreach ($values as $i => $value) {
            $property = $meta->generated[$i];
            Hydrator::assign($entity, $property, Converter::fromDb($value, $meta->fields[$property]['type']));
        }
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
