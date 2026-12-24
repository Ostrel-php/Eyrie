---
title: "Tracker"
description: "The change tracking of chosen entities, returned by Database::track()."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A `Tracker` is returned by `$db->track(...$entities)`. It keeps a snapshot of each entity, and `save()` writes the columns that changed since.

## Tracker

```php
final class Eyrie\Tracker
```

Opt-in change tracking of the given entities: save() writes the columns changed since they were tracked.

### track()

```php
public function track(object ...$entities): void
```

Takes a snapshot of more entities, such as ones inserted after the tracker was created.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `...$entities` | `object` |  | entities loaded or inserted before |

### save()

```php
public function save(): int
```

Writes the columns that changed since the snapshot of each entity, one UPDATE for each changed entity, in a transaction:
all the changes are written or none. The snapshots then follow the written values, so that a second save() writes
nothing.

**Returns** `int`: number of updated entities

**Throws** `StaleEntityException`: when an entity with a #[Version] was changed since it was loaded

**Throws** `\PDOException`: when the database refuses the statement
