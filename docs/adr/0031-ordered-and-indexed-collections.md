# ADR 0031: Ordered and indexed collections

- **Status:** Accepted
- **Date:** 2026-12-25
- **Version:** 1.1.0

## Context

A collection loaded by `include()` is a list, ordered by the primary key of its entities ([ADR 0009](0009-relations.md)). Two needs come back:

- **An order:** the lines of an order by their position, the messages of a thread by date. Today the application sorts the array after each query, or writes a query of its own.
- **Keys:** the translations of a product by locale, the settings of an account by name. Today the application builds the array with `array_column($p->translations, null, 'locale')`.

Doctrine has [`#[OrderBy]`][doctrine-orderby] on a collection, and [`indexBy`][doctrine-indexby] on `OneToMany` and `ManyToMany`. The Rector rule of [ADR 0023](0023-rector-conversions.md) keeps them as attributes left to handle.

A closure in an attribute would need [PHP 8.5][closures-const], and Eyrie supports 8.4 ([ADR 0002](0002-php-version-strategy.md)): the properties are named by strings, as in `#[Index]` and `#[Unique]`.

## Options

### A. Arguments of `#[ReferencedBy]` and `#[LinkedBy]` (chosen)

```php
#[ReferencedBy(Line::class, 'order', orderBy: ['position' => \SortDirection::Ascending])]
public array $lines;

/** @var array<string, Translation> */
#[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
public array $translations;
```

- **For:** the collection is described in one place. Two optional arguments at the end of the constructors: no break.
- **Against:** the attributes have more arguments.

### B. Attributes of their own, `#[OrderBy]` and `#[IndexBy]`

- **For:** the names of Doctrine.
- **Against:** two public classes more, which mean nothing without `#[ReferencedBy]` or `#[LinkedBy]`, and must be checked against them.

### C. An order given to `include()`

`include(fn(Order $o) => $o->lines, orderBy: ...)`, or `usort()` in the closure.

- **For:** each query chooses its order.
- **Against:** the order of a collection is most often always the same; a query with another order can still query the entity itself.

## Decision

Option A.

1. **`orderBy`:** the properties of the entity of the collection, with a `\SortDirection` each, in order. A property of a value object is named by its path, such as `price.amount`. The primary key follows, so that the order is the same at each load. The nulls are sorted as `orderBy()` sorts them: last in ascending order, on every database, as on PostgreSQL ([ADR 0022](0022-sqlite.md), [ADR 0024](0024-mysql.md)).
2. **`indexBy`:** a property of the entity of the collection, or the path of one in a value object, an `int`, a `string` or a backed enum, which cannot be null. The collection is an array whose keys are its values; the value of an enum is the key. Two entities of one collection with the same key throw a `LogicException`: one of them would be lost without notice. A `#[Unique]` on the property, with the foreign key, guarantees it in the database.
3. **Where they apply:** the collections loaded by `include()`, with or without `array_filter()`. The subqueries of `array_any()`, `array_all()` and `count()` do not depend on the order, nor on the keys.
4. **Checks:** an unknown property, a relation, a type that cannot be a key, or a nullable one, throws a `MappingException` when a query includes the collection. The warm-up, `eyrie:lint`, the PHPStan rule and the schema check report it before. A single entity of `#[ReferencedBy]` refuses both arguments.
5. **Rector:** the rule of ADR 0023 converts `#[ORM\OrderBy]` and `indexBy` of Doctrine into these arguments. The ones that Eyrie refuses, such as an association, stay in the attributes of Doctrine.

### Not in this version

- An order by a property of a related entity, such as the name of the author of each comment.
- `EXTRA_LAZY` collections, and collections that are not loaded: Eyrie has no lazy loading ([ADR 0009](0009-relations.md)).

## Consequences

- The SQL of a collection without `orderBy` does not change.
- The arrays of a collection with `indexBy` are not lists: `array_values()` gives one back. `array_any()`, `array_all()` and `count()` read them in the same way in a query.

[doctrine-orderby]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/attributes-reference.html#orderby
[doctrine-indexby]: https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/tutorials/working-with-indexed-associations.html
[closures-const]: https://wiki.php.net/rfc/closures_in_const_expr
