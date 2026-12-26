<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Sql\Dialect;
use Eyrie\Sql\Mysql;

/**
 * Writes entities by primary key. Stateless: only the given entities are written.
 *
 * @phpstan-import-type ManyToManyRelation from Metadata
 *
 * @internal
 */
final readonly class Persister
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Inserts entities, each one after the ones it refers to: their primary keys may be assigned by the database. The
     * entities of a class that write the same columns share a statement.
     *
     * @param array<object> $entities
     */
    public function insert(array $entities): void
    {
        foreach ($this->sort($entities) as $group) {
            $batch = $columns = [];
            $meta = Metadata::for($group[0]::class);
            foreach ($group as $entity) {
                $this->checkTenant($entity, $meta);
                if (null !== $meta->version && !\array_key_exists($meta->version, Hydrator::values($entity))) {
                    Hydrator::assign($entity, $meta->version, 1);
                }
                $row = $this->row($entity, $meta);
                if ([] !== $batch && ([] === $row || array_keys($row) !== $columns || \count($batch) >= $this->db->dialect->insertedRows(\count($row)))) {
                    $this->insertBatch($meta, $columns, $batch);
                    $batch = [];
                }
                $columns = array_keys($row);
                $batch[] = [$entity, $row];
            }
            $this->insertBatch($meta, $columns, $batch);
        }
    }

    /**
     * Inserts the entities of a class, or updates the row that has the same unique key, then gives each one the primary key
     * and the computed values of its row.
     *
     * @param non-empty-list<object> $entities
     * @param list<list<string>>     $paths    the properties of the key
     * @param bool                   $update   false: a row that exists is left unchanged
     */
    public function upsert(array $entities, array $paths, bool $update): void
    {
        $meta = Metadata::for($entities[0]::class);
        foreach ($entities as $entity) {
            if ($entity::class !== $meta->class) {
                throw new InvalidArgumentException(\sprintf('Expected entities of %s, %s given', $meta->class, $entity::class));
            }
        }
        if (null !== $meta->version) {
            throw new LogicException("{$meta->class} has a #[Version], which an upsert cannot check: use insert() and update()");
        }
        $unique = $this->uniqueKey($meta, $paths, $entities);
        $where = $unique['where'] ?? '';
        $isVisible = null !== $meta->softDelete && 1 === preg_match('/\b'.$meta->softDeleteColumn().'\b"?\s+IS\s+NULL\b/i', $where) && 1 !== preg_match('/\bOR\b|\bNOT\s*\(/i', $where);
        if (!$update && null !== $meta->softDelete && !$isVisible) {
            throw new LogicException("{$meta->class} has a #[SoftDelete]: insertMissing() would leave a deleted row that has the key, which no query returns. Use upsert(), which restores it, or a #[Unique] with where: '{$meta->softDeleteColumn()} IS NULL'");
        }
        $seen = [];
        foreach ($this->sort($entities) as $group) {
            $batch = $columns = [];
            foreach ($group as $entity) {
                $this->checkTenant($entity, $meta);
                if (null !== $meta->softDelete && !\array_key_exists($meta->softDelete, Hydrator::values($entity))) {
                    Hydrator::assign($entity, $meta->softDelete, null); // written, to restore a deleted row
                }
                $row = $this->row($entity, $meta);
                if ($isVisible && null !== $row[$meta->softDeleteColumn()]) {
                    throw new LogicException("A deleted {$meta->class} is given to an upsert whose key leaves the deleted rows out: it would be inserted each time, next to the visible row. Use update() or delete()");
                }
                $key = self::uniqueValue($row, $unique['columns'], $meta);
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException(\sprintf('Two entities of %s have the same key %s: give each row once', $meta->class, $key));
                }
                $seen[$key] = true;
                if ([] !== $batch && (array_keys($row) !== $columns || \count($batch) >= $this->db->dialect->insertedRows(\count($row)))) {
                    $this->upsertBatch($meta, $unique, $columns, $batch, $update);
                    $batch = [];
                }
                $columns = array_keys($row);
                $batch[$key] = [$entity, $row];
            }
            $this->upsertBatch($meta, $unique, $columns, $batch, $update);
        }
    }

    /**
     * The unique key made of the given properties.
     *
     * @param list<list<string>>     $paths
     * @param non-empty-list<object> $entities
     *
     * @return array{columns: non-empty-list<string>, where: ?string}
     */
    private function uniqueKey(Metadata $meta, array $paths, array $entities): array
    {
        $columns = [];
        foreach ($paths as $path) {
            $columns = [...$columns, ...array_values(1 === \count($path) ? $meta->columns($path[0]) : throw new LogicException('The key of an upsert is made of properties of the entity, such as fn(Product $p) => $p->sku'))];
        }
        $keys = $meta->uniqueKeys();
        $sorted = static function (array $columns): array {
            sort($columns);

            return $columns;
        };
        $tenant = $meta->tenantColumn();
        if (null !== $tenant && !\in_array($tenant, $columns, true)) {
            throw new LogicException("The key of an upsert of {$meta->class} must contain its #[Tenant], so that the row of another tenant is never updated");
        }
        $unique = array_find($keys, static fn (array $key) => $sorted($key['columns']) === $sorted($columns))
            ?? throw new LogicException(\sprintf('%s is neither the primary key nor a #[Unique] of %s: the database could not find the row by it', implode(', ', array_map(static fn (array $path) => '$'.implode('->', $path), $paths)), $meta->class));
        if ($this->db->dialect instanceof Mysql) {
            // without a key given, the primary key that the database generates cannot conflict
            $given = array_any($entities, static fn (object $entity) => [] !== array_intersect($meta->keys, array_keys(Hydrator::values($entity))));
            $others = array_filter($keys, static fn (array $key, int $i) => $key !== $unique && ($given || 0 !== $i), \ARRAY_FILTER_USE_BOTH);
            if ([] !== $others) {
                throw new LogicException(\sprintf('%s has another unique key (%s): MySQL and MariaDB would update the row that has the same value for any of them', $meta->class, implode(', ', array_merge(...array_column($others, 'columns')))));
            }
        }

        return $unique;
    }

    /**
     * The values of a key in a row, to tell its entity among the rows that the database returns.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     */
    private static function uniqueValue(array $row, array $columns, Metadata $meta): string
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            $values[] = \is_int($value) || \is_string($value) ? (string) $value : throw new LogicException(\sprintf('The column "%s" of %s has no value, or one that is not an integer nor a text: an upsert finds the row by it', $column, $meta->class));
        }

        return json_encode($values, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{columns: non-empty-list<string>, where: ?string}   $unique
     * @param list<string>                                             $columns
     * @param array<string, array{0: object, 1: array<string, mixed>}> $batch   by key
     */
    private function upsertBatch(Metadata $meta, array $unique, array $columns, array $batch, bool $update): void
    {
        $updated = $update ? array_values(array_diff($columns, $unique['columns'], $meta->keyColumns())) : [];
        $sql = \sprintf(
            'INSERT INTO "%s" ("%s") VALUES %s %s',
            $meta->table,
            implode('", "', $columns),
            implode(', ', array_fill(0, \count($batch), '('.self::placeholders(\count($columns)).')')),
            $this->db->dialect->conflict($unique['columns'], $unique['where'], $updated),
        );
        $params = [];
        foreach ($batch as [, $row]) {
            array_push($params, ...array_values($row));
        }
        $keys = array_values(array_diff($meta->keys, array_keys($meta->relations)));
        $returned = [...$keys, ...$meta->generated];
        if ([] === $returned) {
            $this->db->execute($sql, $params);

            return;
        }
        $read = '"'.implode('", "', $unique['columns']).'", '.self::returning($returned, $meta);
        $rows = [];
        if ($this->db->dialect->returns('INSERT')) {
            $rows = $this->db->fetchAll("$sql RETURNING $read", $params);
        } else {
            $this->db->execute($sql, $params);
        }
        $found = [];
        foreach ($rows as $row) {
            $found[json_encode(array_map(strval(...), \array_slice($row, 0, \count($unique['columns']))), \JSON_THROW_ON_ERROR)] = \array_slice($row, \count($unique['columns']));
        }
        // a row left unchanged is not returned, and MySQL returns none
        $missing = array_diff_key($batch, $found);
        if ([] !== $missing) {
            $tuples = implode(', ', array_fill(0, \count($missing), '('.self::placeholders(\count($unique['columns'])).')'));
            $params = [];
            foreach ($missing as [, $row]) {
                array_push($params, ...array_map(static fn (string $column) => $row[$column], $unique['columns']));
            }
            $select = \sprintf('SELECT %s FROM "%s" WHERE ("%s") IN (%s)%s', $read, $meta->table, implode('", "', $unique['columns']), $tuples, null === $unique['where'] ? '' : " AND ({$unique['where']})");
            foreach ($this->db->fetchAll($select, $params) as $row) {
                $found[json_encode(array_map(strval(...), \array_slice($row, 0, \count($unique['columns']))), \JSON_THROW_ON_ERROR)] = \array_slice($row, \count($unique['columns']));
            }
        }
        foreach ($batch as $key => [$entity]) {
            $row = $found[$key] ?? throw new LogicException("The row of {$meta->class} with the key $key was not found after the upsert: the collation of the database may compare its key in another way");
            foreach ($keys as $k => $property) {
                Hydrator::assign($entity, $property, $this->fromDb($row[$k], $meta, $property));
            }
            $this->assign($entity, $meta, \array_slice($row, \count($keys)));
        }
    }

    /**
     * The entities grouped by class, each group after the ones of the entities that it refers to. The ones of a class keep
     * their order, unless they refer to each other. An entity given twice is kept once.
     *
     * @param array<object> $entities
     *
     * @return list<non-empty-list<object>>
     */
    public function sort(array $entities): array
    {
        $given = $edges = $inside = $classes = $groups = [];
        foreach ($entities as $entity) {
            $given[spl_object_id($entity)] = $entity;
        }
        foreach ($given as $id => $entity) {
            $edges[$id] = $inside[$id] = [];
            $classes[$entity::class] ??= [];
            foreach (self::foreignKeys($entity) as $property) {
                $related = Hydrator::read($entity, $property);
                if (!\is_object($related) || !isset($given[$target = spl_object_id($related)])) {
                    continue;
                }
                $edges[$id][$target] = $target;
                if ($related::class === $entity::class) {
                    $inside[$id][$target] = $target;
                } else {
                    $classes[$entity::class][$related::class] = $related::class;
                }
            }
        }
        // the mapping first: the relations of an entity that was read are not all loaded
        [$order, $cycle] = self::levels(self::relatedClasses(array_keys($classes)));
        if (null !== $cycle) {
            [$order, $cycle] = self::levels($classes);
        }
        if (null !== $cycle) {
            [$order, $inside] = [[], $edges]; // two classes refer to each other: their entities are sorted one by one
        }
        for ([$levels, $cycle] = self::levels($inside); null !== $cycle; [$levels, $cycle] = self::levels($inside)) {
            [$from, $to] = $cycle;
            $this->checkKey($given[$to], $given[$from]);
            unset($inside[$from][$to]);
        }
        foreach ($given as $id => $entity) {
            $groups[($order[$entity::class] ?? 0).'.'.$levels[$id].'.'.$entity::class][] = $entity;
        }
        uksort($groups, static fn (string $a, string $b) => \array_slice(explode('.', $a, 3), 0, 2) <=> \array_slice(explode('.', $b, 3), 0, 2));

        return array_values($groups);
    }

    /**
     * The other classes of a list that each one can refer to.
     *
     * @param list<class-string> $classes
     *
     * @return array<class-string, array<class-string, class-string>>
     */
    private static function relatedClasses(array $classes): array
    {
        $related = [];
        foreach ($classes as $class) {
            $related[$class] = [];
            foreach (Metadata::for($class)->relations as $relation) {
                foreach ('many-to-one' === $relation['kind'] ? $classes : [] as $other) {
                    if ($other !== $class && is_a($other, $relation['target'], true)) {
                        $related[$class][$other] = $other;
                    }
                }
            }
        }

        return $related;
    }

    /**
     * The number of nodes that each one must wait for, or the edge that closes a cycle.
     *
     * @param array<int|string, array<int|string, int|string>> $edges the nodes that each one refers to
     *
     * @return array{array<int|string, int>, array{int|string, int|string}|null}
     */
    private static function levels(array $edges): array
    {
        $levels = [];
        $visit = static function (int|string $node) use (&$visit, &$levels, $edges): ?array {
            $levels[$node] = -1; // being visited
            $level = 0;
            foreach ($edges[$node] as $next) {
                $cycle = 0 > ($levels[$next] ?? 0) ? [$node, $next] : (isset($levels[$next]) ? null : $visit($next));
                if (null !== $cycle) {
                    return $cycle;
                }
                $level = max($level, $levels[$next] + 1);
            }
            $levels[$node] = $level;

            return null;
        };
        foreach (array_keys($edges) as $node) {
            /** @var array{int|string, int|string}|null $cycle */
            $cycle = isset($levels[$node]) ? null : $visit($node);
            if (null !== $cycle) {
                return [[], $cycle];
            }
        }

        return [$levels, null];
    }

    /** @return list<string> the many-to-one relations of an entity that can be read: the ones of the primary key for a reference */
    private static function foreignKeys(object $entity): array
    {
        $meta = Metadata::for($entity::class);
        $properties = array_keys(array_filter($meta->relations, static fn (array $relation) => 'many-to-one' === $relation['kind']));

        return [] !== $properties && new \ReflectionClass($entity)->isUninitializedLazyObject($entity) ? array_values(array_intersect($properties, $meta->keys)) : $properties;
    }

    /** Two entities that refer to each other can only be written when the primary key of the first one is known. */
    private function checkKey(object $related, object $entity): void
    {
        try {
            self::key($related, $this->db->dialect);
        } catch (\LogicException $e) {
            throw new LogicException(\sprintf('%s and %s refer to each other: insert one of them without the other, then update it', $entity::class, $related::class), previous: $e);
        }
    }

    /**
     * @param list<string>                                    $columns
     * @param list<array{0: object, 1: array<string, mixed>}> $batch
     */
    private function insertBatch(Metadata $meta, array $columns, array $batch): void
    {
        $values = '('.self::placeholders(\count($columns)).')';
        $keys = array_values(array_diff($meta->keys, array_keys($meta->relations)));
        $returned = [...$keys, ...$meta->generated];
        $sql = [] === $columns
            ? \sprintf('INSERT INTO "%s" %s', $meta->table, $this->db->dialect->defaults())
            : \sprintf('INSERT INTO "%s" ("%s") VALUES %s', $meta->table, implode('", "', $columns), implode(', ', array_fill(0, \count($batch), $values)));
        $params = [];
        foreach ($batch as [, $row]) {
            array_push($params, ...array_values($row));
        }
        if ([] === $returned) {
            $this->db->execute($sql, $params);

            return;
        }
        if (!$this->db->dialect->returns('INSERT')) {
            $this->insertNumbered($meta, $batch, $sql, $params);

            return;
        }
        // in the order of the values: see Dialect::insertedRows()
        $rows = $this->db->fetchAll($sql.' RETURNING '.self::returning($returned, $meta), $params);
        foreach ($batch as $i => [$entity]) {
            $row = $rows[$i] ?? throw new LogicException("INSERT INTO {$meta->table} returned no primary key");
            $this->assign($entity, $meta, \array_slice($row, \count($keys)));
            foreach ($keys as $k => $property) {
                if (!\array_key_exists($property, Hydrator::values($entity))) {
                    Hydrator::assign($entity, $property, $this->fromDb($row[$k], $meta, $property));
                }
            }
        }
    }

    /**
     * Without RETURNING: the database only tells the first key that it numbered, and the others follow it.
     *
     * @param list<array{0: object, 1: array<string, mixed>}> $batch
     * @param list<mixed>                                     $params
     */
    private function insertNumbered(Metadata $meta, array $batch, string $sql, array $params): void
    {
        $missing = array_values(array_filter($meta->keys, static fn (string $property) => isset($meta->fields[$property]) && !\array_key_exists($property, Hydrator::values($batch[0][0]))));
        $refused = static fn () => new LogicException("{$meta->class}::\${$missing[0]} has no value: MySQL only tells the keys that it numbers, give the other ones in PHP");
        if (1 < \count($missing) || ([] !== $missing && 'int' !== $meta->fields[$missing[0]]['type'])) {
            throw $refused();
        }
        $this->db->execute($sql, $params);
        if ([] !== $missing) {
            [$first, $step] = $this->db->dialect instanceof Mysql ? $this->db->dialect->numbered() : [0, 1];
            foreach ($batch as $i => [$entity]) {
                Hydrator::assign($entity, $missing[0], 0 < $first ? $first + $i * $step : throw $refused());
            }
        }
        if ([] !== $meta->generated) {
            foreach ($batch as [$entity]) {
                $this->assign($entity, $meta, $this->computed($entity, $meta));
            }
        }
    }

    /**
     * The values that the database computed for an entity, read after it was written.
     *
     * @return list<int|float|string|bool|null>
     */
    private function computed(object $entity, Metadata $meta): array
    {
        [$where, $params] = $this->identity($entity, $meta, null);

        return $this->db->fetchAll(\sprintf('SELECT %s FROM "%s" WHERE %s', self::returning($meta->generated, $meta), $meta->table, $where), $params)[0] ?? [];
    }

    private function fromDb(int|float|string|bool|null $value, Metadata $meta, string $property): mixed
    {
        return Converter::fromDb($value, $this->db->dialect->type($meta->fields[$property]['type'], $meta->fields[$property]['sqlType']));
    }

    /**
     * @param list<string>|null $columns the columns to write, every mapped column when null
     *
     * @return int number of updated rows
     */
    public function update(object $entity, ?array $columns = null): int
    {
        $meta = Metadata::for($entity::class);
        $this->checkTenant($entity, $meta, assign: false);
        $row = $this->row($entity, $meta);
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
        [$where, $keyParams] = $this->identity($entity, $meta, $version);
        $sql = \sprintf('UPDATE "%s" SET %s WHERE %s', $meta->table, $set, $where);
        $params = [...array_values($row), ...$keyParams];
        if ([] === $meta->generated || !$this->db->dialect->returns('UPDATE')) {
            $updated = $this->db->execute($sql, $params);
            if ([] !== $meta->generated && 0 < $updated) {
                $this->assign($entity, $meta, $this->computed($entity, $meta));
            }
        } else {
            $rows = $this->db->fetchAll($sql.' RETURNING '.self::returning($meta->generated, $meta), $params);
            $updated = \count($rows);
            $this->assign($entity, $meta, $rows[0] ?? []);
        }
        // MySQL counts the changed rows only, unless the connection was opened with ATTR_FOUND_ROWS
        if (0 === $updated && (null !== $version || ($this->tenanted($meta) && !($this->db->dialect instanceof Mysql && $this->exists($meta, $where, $keyParams))))) {
            throw new StaleEntityException($entity, implode(', ', self::key($entity, $this->db->dialect)));
        }
        if (null !== $version) {
            Hydrator::assign($entity, $version['property'], $version['value'] + 1);
        }
        Hydrator::written($entity);

        return $updated;
    }

    /** @return int number of deleted rows */
    public function delete(object $entity): int
    {
        $meta = Metadata::for($entity::class);
        $version = self::version($entity, $meta);
        [$where, $params] = $this->identity($entity, $meta, $version);
        $deleted = $this->db->execute(\sprintf('DELETE FROM "%s" WHERE %s', $meta->table, $where), $params);

        return 0 < $deleted || (null === $version && !$this->tenanted($meta)) ? $deleted : throw new StaleEntityException($entity, implode(', ', self::key($entity, $this->db->dialect)));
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
        array_map($this->checkOwned(...), [$entity, ...$targets]);
        $id = $this->id($entity);
        $added = 0;
        foreach (array_chunk($targets, max(1, intdiv($this->db->dialect->maxParameters(), 2))) as $chunk) {
            $params = [];
            foreach ($chunk as $target) {
                array_push($params, $id, $this->target($target, $relation));
            }
            $added += $this->db->execute($this->db->dialect->link($relation['table'], $relation['column'], $relation['targetColumn'], \count($chunk)), $params);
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
        array_map($this->checkOwned(...), [$entity, ...$targets]);
        $keys = array_map(fn (object $target) => $this->target($target, $relation), $targets);

        return $this->db->execute(
            \sprintf('DELETE FROM "%s" WHERE "%s" = ? AND "%s"%s', $relation['table'], $relation['column'], $relation['targetColumn'], $this->db->dialect->in($keys)),
            [$this->id($entity), $this->db->dialect->list($keys)],
        );
    }

    /** @param ManyToManyRelation $relation */
    private function target(object $entity, array $relation): int|string
    {
        return $entity instanceof $relation['target'] ? $this->id($entity) : throw new InvalidArgumentException(\sprintf('Expected a %s, %s given', $relation['target'], $entity::class));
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
            'value' => \is_int($value) ? $value : throw new LogicException("{$meta->class} has no version: load or insert it first"),
        ];
    }

    /**
     * The condition matching the row of an entity, in the version that was loaded.
     *
     * @param array{property: string, column: string, value: int}|null $version
     *
     * @return array{string, list<int|string>}
     */
    private function identity(object $entity, Metadata $meta, ?array $version): array
    {
        $where = implode(' AND ', array_map(static fn (string $column) => "\"$column\" = ?", $meta->keyColumns()));
        $key = self::key($entity, $this->db->dialect);
        if ($this->tenanted($meta)) {
            $where .= \sprintf(' AND "%s" = ?', $meta->tenantColumn());
            $key[] = $this->db->tenant($meta->class)['value'] ?? throw new LogicException('A tenant has a value');
        }

        return null === $version ? [$where, $key] : [$where.\sprintf(' AND "%s" = ?', $version['column']), [...$key, $version['value']]];
    }

    /** @return non-empty-list<int|string> the values of the primary key, in the order of its columns */
    public static function key(object $entity, Dialect $dialect): array
    {
        $meta = Metadata::for($entity::class);
        $key = [];
        foreach ($meta->keys as $property) {
            $value = Hydrator::read($entity, $property); // the other properties of a reference cannot be read
            if (\is_object($value) && isset($meta->relations[$property])) {
                array_push($key, ...self::key($value, $dialect));
                continue;
            }
            $value = $dialect->value($value, $meta->fields[$property]['sqlType'] ?? null);
            $key[] = \is_int($value) || \is_string($value) ? $value : throw new LogicException("{$meta->class} has no primary key value: insert it first");
        }

        return $key;
    }

    /** The primary key of an entity linked by a many-to-many relation. */
    private function id(object $entity): int|string
    {
        $meta = Metadata::for($entity::class);

        return self::key($entity, $this->db->dialect)[(int) array_search($meta->id, $meta->keys, true)]; // Metadata::$id refuses a composite key
    }

    /** Refuses an entity of another tenant, when its tenant is not loaded too: its row is read. */
    private function checkOwned(object $entity): void
    {
        $meta = Metadata::for($entity::class);
        if (!$this->tenanted($meta)) {
            return;
        }
        $reference = new \ReflectionClass($entity)->isUninitializedLazyObject($entity);
        if (!$reference) {
            $this->checkTenant($entity, $meta, assign: false);
        }
        [$where, $params] = $this->identity($entity, $meta, null);
        if (($reference || !\array_key_exists((string) $meta->tenant, Hydrator::values($entity))) && !$this->exists($meta, $where, $params)) {
            throw new LogicException(\sprintf('%s %s belongs to another tenant than the one of the database, or does not exist', $meta->class, implode(', ', self::key($entity, $this->db->dialect))));
        }
    }

    /** @param list<mixed> $params */
    private function exists(Metadata $meta, string $where, array $params): bool
    {
        return [] !== $this->db->fetchAll(\sprintf('SELECT 1 FROM "%s" WHERE %s', $meta->table, $where), $params);
    }

    /** Whether the writes of an entity are limited to the rows of a tenant: it has a #[Tenant], and forTenant() was used. */
    private function tenanted(Metadata $meta): bool
    {
        return null !== $meta->tenant && null !== $this->db->tenant($meta->class)['value'];
    }

    /**
     * Refuses an entity of another tenant than the one of the database.
     *
     * @param bool $assign gives the tenant to an entity that has none: on insert
     */
    private function checkTenant(object $entity, Metadata $meta, bool $assign = true): void
    {
        if (null === $meta->tenant) {
            return;
        }
        ['value' => $value, 'entity' => $tenant] = $this->db->tenant($meta->class);
        if (null === $value) {
            return;
        }
        $property = $meta->tenant;
        $relation = $meta->relations[$property] ?? null;
        if (!\array_key_exists($property, Hydrator::values($entity))) {
            if (!$assign) {
                return; // the condition of the write keeps it to the rows of the tenant
            }
            Hydrator::assign($entity, $property, null === $relation ? $value : ($tenant ?? $this->db->reference($relation['target'], $value)));

            return;
        }
        $current = Hydrator::read($entity, $property);
        $current = \is_object($current) && null !== $relation ? self::key($current, $this->db->dialect)[0] : $this->db->dialect->value($current, $meta->fields[$property]['sqlType'] ?? null);
        if (!\is_scalar($current) || (string) $current !== (string) $value) {
            throw new LogicException(\sprintf('%s belongs to another tenant than the one of the database (%s)', $meta->class, $value));
        }
    }

    /**
     * The database values of the initialized fields and many-to-one relations, by column.
     *
     * @return array<string, mixed>
     */
    public function row(object $entity, Metadata $meta): array
    {
        $dialect = $this->db->dialect;
        $values = Hydrator::values($entity);
        $row = [];
        foreach ($meta->fields as $property => $field) {
            if (\array_key_exists($property, $values) && !\in_array($property, $meta->generated, true)) {
                $row[$field['column']] = $dialect->value($values[$property], $field['sqlType']);
            }
        }
        foreach ($meta->objects as $property => $object) {
            if (\array_key_exists($property, $values)) { // a nested one is written with the object around it
                $row += array_combine($meta->columns($property), Converter::values($values[$property], $meta, $property, $dialect));
            }
        }
        foreach ($meta->relations as $property => $relation) {
            if ('many-to-one' !== $relation['kind'] || !\array_key_exists($property, $values)) {
                continue;
            }
            $related = $values[$property];
            if (Hydrator::hides($entity, $property, $related)) {
                continue;
            }
            $columns = array_values($meta->columns($property));
            $key = \is_object($related) ? self::key($related, $dialect) : array_fill(0, \count($columns), null);
            foreach ($columns as $i => $column) {
                // a column shared with another property: only one of them may give its value
                if (isset($row[$column]) && null !== $key[$i] && (string) $row[$column] !== (string) $key[$i]) { // @phpstan-ignore cast.string (a key is an int or a string)
                    throw new LogicException(\sprintf('%s::$%s gives %s to the column "%s", and another property %s', $meta->class, $property, $key[$i], $column, $row[$column])); // @phpstan-ignore argument.type
                }
                $row[$column] ??= $key[$i];
            }
        }

        return $row;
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
    private function assign(object $entity, Metadata $meta, array $values): void
    {
        foreach ($values as $i => $value) {
            $property = $meta->generated[$i];
            Hydrator::assign($entity, $property, $this->fromDb($value, $meta, $property));
        }
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
