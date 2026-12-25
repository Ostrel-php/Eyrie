<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Exception\StaleEntityException;
use Eyrie\Mapping\Metadata;

/**
 * Opt-in change tracking of the given entities: save() writes the columns changed since they were tracked.
 */
final class Tracker
{
    /** @var \WeakMap<object, array<string, mixed>> snapshot by entity: a forgotten entity is not kept alive */
    private \WeakMap $snapshots;

    /**
     * @param \Closure(\Closure): mixed $transaction see Database::transaction()
     *
     * @internal created by Database::track()
     */
    public function __construct(private readonly Persister $persister, private readonly \Closure $transaction)
    {
        $this->snapshots = new \WeakMap();
    }

    /**
     * Takes a snapshot of more entities, such as ones inserted after the tracker was created.
     *
     * @param object ...$entities entities loaded or inserted before
     */
    public function track(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->snapshots[$entity] = $this->persister->row($entity, Metadata::for($entity::class));
        }
    }

    /**
     * Writes the columns that changed since the snapshot of each entity, one UPDATE for each changed entity, in a transaction:
     * all the changes are written or none. The snapshots then follow the written values, so that a second save() writes
     * nothing.
     *
     * @return int number of updated entities
     *
     * @throws StaleEntityException when an entity with a #[Version] was changed since it was loaded
     * @throws \PDOException        when the database refuses the statement
     */
    public function save(): int
    {
        $updated = 0;
        $rows = [];
        $entities = [];
        foreach ($this->snapshots as $entity => $snapshot) {
            $entities[] = $entity;
        }
        $before = Hydrator::snapshot($entities);
        // in a transaction: all the changes are written or none, and the snapshots change only after the commit
        try {
            ($this->transaction)(function () use (&$updated, &$rows): void {
                foreach ($this->snapshots as $entity => $snapshot) {
                    $row = $this->persister->row($entity, Metadata::for($entity::class));
                    $changed = array_keys(array_filter($row, static fn (mixed $value, string $column) => !\array_key_exists($column, $snapshot) || $snapshot[$column] !== $value, \ARRAY_FILTER_USE_BOTH));
                    if ([] !== $changed) {
                        $updated += $this->persister->update($entity, $changed);
                        $row = $this->persister->row($entity, Metadata::for($entity::class)); // with its new version
                    }
                    $rows[] = [$entity, $row];
                }
            });
        } catch (\Throwable $e) {
            Hydrator::restore($entities, $before); // the versions given by the rolled back writes
            throw $e;
        }
        foreach ($rows as [$entity, $row]) {
            $this->snapshots[$entity] = $row;
        }

        return $updated;
    }
}
