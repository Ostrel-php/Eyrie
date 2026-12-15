# ADR 0010: Writes

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Doctrine writes through its unit of work: every loaded entity is tracked, and `flush()` compares all of them with their snapshot. The cost grows with what was read, not with what changed, and the moment a query runs is hard to predict.

Eyrie reads without tracking ([ADR 0001](0001-positioning.md)). Writes must stay explicit and cheap, and the most common bulk changes should not need to load entities at all.

## Decision

### Commands on entities

```php
$db->insert($user);   // INSERT ... RETURNING id, assigned when the entity had none
$db->update($user);   // UPDATE every mapped column, by primary key
$db->delete($user);   // DELETE by primary key
```

1. Only initialized properties are written: an uninitialized property keeps its database default on insert, and is left unchanged on update.
2. A many-to-one relation is written as its foreign key, from the primary key of the related entity. A related entity without a primary key must be inserted first. Collections are never written: each entity of a collection is written on its own.

3. `insert()` groups the consecutive entities of the same class writing the same columns into one `INSERT ... VALUES (...), (...) RETURNING id`, split at 65,535 parameters. A group is sent before an entity that refers to one of its entities. The ids are assigned in the order of the returned rows: PostgreSQL returns them in the order of the values, as Django's `bulk_create()` relies on, although its documentation does not promise it.

### Links of many-to-many relations

`$db->link($user, fn(User $u) => $u->tags, $tag)` and `unlink()` write the link table, whose rows are not entities. Comparing a collection with its previous content was rejected: it needs the whole collection to be loaded, and hides the statements. Adding an existing link does nothing (`ON CONFLICT DO NOTHING`).

### Optimistic locking

An `int` property with `#[Version]` is part of the `WHERE` clause of `update()` and `delete()`, and incremented by each write, from 1. When no row matches, `StaleEntityException` is thrown. It is opt-in by entity: the other ones keep the last write. A set-based `update()` increments the version without checking it, so that the entities loaded before are detected as stale.

### Set-based operations

```php
$db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Pending)->delete();
$db->from(User::class)->where(fn(User $u) => $u->age < 18)->update(fn(User $u) => ['status' => UserStatus::Pending]);
```

They are translated like queries ([ADR 0003](0003-closure-translation.md)) and run as a single statement, returning the number of rows. When the filter needs joins, or uses `orderBy()`, `take()` or `skip()`, the rows are selected by primary key in a subquery. An assignment only writes columns of the entity itself.

### Opt-in change tracking

```php
$changes = $db->track($user, $order);
$user->email = 'new@example.com';
$changes->save();     // UPDATE "users" SET "email" = ? WHERE "id" = ?
```

`track()` takes a snapshot of the given entities only. `save()` writes the columns that changed since the snapshot, then takes a new one. The snapshots are kept in a `WeakMap`: an entity that is no longer used is forgotten, which keeps worker mode free of leaks ([ADR 0005](0005-runtimes.md)).

### Transactions

`$db->transaction(fn(Database $db) => ...)` commits when the closure returns and rolls back when it throws. A nested call uses a savepoint.

## Consequences

- No hidden write and no global unit of work: the cost of a write is the statement it runs.
- Not covered yet: cascades, and the insertion order of new related entities, which is the order of the arguments.
- After a rollback, the entities keep the version and the ids they were given: they must be loaded again.
