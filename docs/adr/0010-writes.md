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
- Not covered yet: cascades, optimistic locking, insertion order of new related entities, and batching several inserts into one statement.
