<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Mapping\Metadata;

/**
 * Opt-in change tracking of the given entities: save() writes the columns changed since they were tracked.
 */
final class Tracker
{
    /** @var \WeakMap<object, array<string, mixed>> snapshot by entity: a forgotten entity is not kept alive */
    private \WeakMap $snapshots;

    /** @internal created by Database::track() */
    public function __construct(private readonly Persister $persister)
    {
        $this->snapshots = new \WeakMap();
    }

    public function track(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->snapshots[$entity] = $this->persister->row($entity, Metadata::for($entity::class));
        }
    }

    /** @return int number of updated entities */
    public function save(): int
    {
        $updated = 0;
        foreach ($this->snapshots as $entity => $snapshot) {
            $row = $this->persister->row($entity, Metadata::for($entity::class));
            $changed = array_keys(array_filter($row, static fn (mixed $value, string $column) => !\array_key_exists($column, $snapshot) || $snapshot[$column] !== $value, \ARRAY_FILTER_USE_BOTH));
            if ([] !== $changed) {
                $updated += $this->persister->update($entity, $changed);
                $row = $this->persister->row($entity, Metadata::for($entity::class)); // with its new version
            }
            $this->snapshots[$entity] = $row;
        }

        return $updated;
    }
}
