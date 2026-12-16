# ADR 0009: Relations

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

An ORM must map relations between entities, let queries navigate them, and load them. Doctrine loads relations lazily through proxies: convenient, but each access may run a query, which hides N+1 queries. Entity Framework Core loads nothing by default and offers `Include()`.

Eyrie queries are closures that keep their PHP meaning ([ADR 0001](0001-positioning.md), principle 3): navigating a relation in a closure must read as plain PHP, and give the same result when the closure runs on loaded entities.

## Decision

### Mapping

```php
#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;                          // many-to-one, column user_id
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public ?Country $country;                   // many-to-one, nullable column country_id
    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;                       // one-to-many
}
```

1. **Many-to-one** by convention: a property typed with a class that has `#[Entity]`. Its column is the property name in snake case followed by `_id`; `#[ForeignKey(...)]` changes it. A nullable type maps a nullable column.
2. **One-to-many**: an `array` property with `#[ReferencedBy(Target::class, 'property')]`, naming the property of the target that holds the foreign key.
3. **One-to-one**: the side holding the foreign key is a many-to-one relation, the uniqueness being a constraint of the database. The other side is a nullable property with `#[ReferencedBy(Target::class, 'property')]`.
4. **Many-to-many**: an `array` property with `#[LinkedBy(Target::class, table: 'user_tags')]`. Each side names the link table, without an owning side; its columns follow the class names (`user_id`, `tag_id`). A link table with more columns is an entity of its own.
5. **Primary key**: the `id` property, or the property marked `#[PrimaryKey]`. Several of them make a composite key, and a many-to-one relation can be one: the entity of a link table with more columns needs no other key. The relations of a key are read with the entity, as references ([ADR 0018](0018-property-types-and-references.md)), since writing it needs them. A relation to such an entity has several columns ([ADR 0021](0021-properties-of-several-columns.md)), except a many-to-many one: its table is then an entity.

### Navigation in closures

| PHP | SQL |
|---|---|
| `$o->user->country->code` | `LEFT JOIN` per many-to-one, then the column |
| `$o->user?->email` | the same: a missing relation gives `NULL` |
| `$u->country === null` | `country_id IS NULL` |
| `$o->user->id` | `user_id`: the primary key of a related entity is the foreign key, without a join |
| `array_any($u->orders, fn(Order $o) => ...)` | `EXISTS (SELECT 1 FROM orders ... AND ...)` |
| `array_all($u->orders, fn(Order $o) => ...)` | `NOT EXISTS (SELECT 1 FROM orders ... AND (...) IS NOT TRUE)` |
| `$u->profile?->bio`, `$u->profile === null` | `LEFT JOIN` on the foreign key of the other side; its primary key `IS NULL` |
| `count($u->orders)` | `(SELECT COUNT(*) FROM orders ...)` |

In a many-to-many collection, the link table is read alone when the closure only uses the primary key of the element, or with `count()`: joining the target made `count()` 18 times slower on 100,000 products.

`array_any()` and `array_all()` are native since PHP 8.4: the closure stays plain PHP, autocompleted, and keeps its meaning in memory. A nested closure can use the parameters of the closures around it (correlated subquery).

Join aliases derive from the navigation path (`"t0.user.country"`): each closure is compiled and cached alone ([ADR 0004](0004-query-cache.md)), and two closures navigating the same path share one join without coordination.

### Loading

1. **No lazy loading.** A relation that is not loaded stays an uninitialized property: reading it throws an `Error`. An N+1 query cannot happen silently.
2. **`include()` loads a relation:**
   - a many-to-one path (`include(fn(Order $o) => $o->user->country)`) is joined and hydrated in the same query;
   - a one-to-many relation (`include(fn(User $u) => $u->orders)`) is loaded by a second query, `WHERE user_id = ANY(...)`, ordered by primary key, then grouped by parent. This avoids the row explosion of a join and runs two queries whatever the number of parents.
   - a many-to-many relation is loaded in the same way, through its link table.
3. **`include()` goes through a collection with one more closure:** `include(fn(User $u) => $u->orders, fn(Order $o) => $o->user->country)`. `$u->orders->user` is not valid PHP, as `$u->orders` is an array, and `array_map()` would be heavier to read for the same result. Each closure keeps its typed parameter, as `ThenInclude()` in Entity Framework Core. One query runs for each collection.
4. Without an identity map, a related entity shared by several rows is hydrated once per row.

### Names of the attributes

The PHP type already says how many entities a property holds. The attributes say how the tables are linked instead of repeating a cardinality: `#[ForeignKey]` (this table holds the key, optional), `#[ReferencedBy]` (the other table holds it) and `#[LinkedBy]` (a third table links both). Version 0.1.0 named them `ManyToOne` and `OneToMany`.

Two entities can each hold a foreign key to the other: both properties are then typed with an entity, without any attribute, and are two independent relations. Nothing keeps them consistent, and one of them must be nullable to insert the first row: a single key with `#[ReferencedBy]` on the other side can be navigated both ways, and is preferred.

## Consequences

- Reading `$order->user` without `include()` fails loudly, instead of running a query.
- An included collection can be filtered since [ADR 0019](0019-streaming-locks-and-subqueries.md), and a relation is compared with an entity since [ADR 0018](0018-property-types-and-references.md).
