# ADR 0034: Upsert of soft deleted rows

- **Status:** Accepted
- **Date:** 2026-12-26
- **Version:** 1.1.0

## Context

Since 0.12.1, `upsert()` and `insertMissing()` refuse an entity with a `#[SoftDelete]` ([ADR 0028](0028-native-filters.md), point 11): the key may match a deleted row, and the entity would get the primary key of a row that no query returns. An import of products by their `sku` is then impossible as soon as a product can be deleted.

## Decision

1. **`upsert()` writes the state of the entity, its deletion included.** An entity whose date of deletion is null, or not initialized, restores the deleted row that has its key: the date is set to null in the row and in the entity. An entity that has a date writes it. This is what `insert()` and `update()` already do with this property.
2. **A unique key that leaves the deleted rows out,** `#[Unique('sku', where: 'deleted_at IS NULL')]`, does not match them: a new row is inserted next to the deleted one, as the key says. An entity that has a date is refused with such a key: its row would never conflict, so each call would insert another one, and leave the visible row. MySQL and MariaDB have no such key.
3. **`insertMissing()` still refuses** an entity with a `#[SoftDelete]`, unless its key leaves the deleted rows out: it changes no existing row, so it could neither insert the entity nor give it a visible row.

### Rejected

- **An option to restore or not.** The entities are the last, variadic parameter of `upsert()`: an option would need another method. An application that must not restore a row reads it first, with `withDeleted()`.

## Consequences

- A call that threw now runs: nothing that worked changes.
- An import restores what a user had deleted. The guide says so next to the example.
