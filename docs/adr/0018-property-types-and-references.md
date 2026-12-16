# ADR 0018: Types of the properties and references

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

An entity could only hold scalars, backed enums and `DateTimeImmutable`. A JSON column or a `Uuid` failed at the first read. Doctrine answers with types, registered by name and repeated on each property.

Writing a relation needed the related entity, so a query only to read a key already known. Comparing a relation with an entity failed, and the closures could not express a number of conditions known at run time.

## Decision

### The type of the property is enough

| Property | Column |
|---|---|
| `array` | `JSONB`, encoded and decoded by Eyrie |
| `\DateTimeImmutable`, `\DateTime` and the classes extending them, such as `CarbonImmutable` | `TIMESTAMPTZ` |
| a class with `fromString()` and `__toString()`, such as the `Uuid` and `Ulid` of Symfony and Ramsey | `TEXT`, or the type of `#[Column]` |
| a class with `#[ValueObject]` | the type taken by its named constructor |

```php
#[ValueObject(from: 'fromCents', to: 'cents')]
final readonly class Money
{
    private function __construct(public int $cents) {}

    public static function fromCents(int $cents): self { return new self($cents); }
}
```

`from` is a static method of the class, `__construct`, or another static method written `Class::method`. `to` is a method or a property. The attribute is set on the class, or on a property for a class of a library: `#[ValueObject(from: 'of')] public BigDecimal $price`.

A conversion belongs to a PHP class, not to a property: a captured value is converted alone, in a comparison, in `in_array()` or in `update()`, without knowing the column on the other side. A class therefore has a single conversion, and two different ones are an error.

A property with another type is refused when the entity is mapped.

### References

`$db->reference(Customer::class, 5)` returns a `Customer` of which only the primary key is known, without a query. It can be assigned to a relation, linked, compared and deleted. Reading another property throws: there is still no lazy loading ([ADR 0009](0009-relations.md)). It is a lazy object of PHP 8.4, whose initializer throws.

### Comparing relations

`$o->customer === $customer` compares the foreign key with the primary key of the entity, and `in_array($o->customer, $customers, true)` a list of them. The class is checked: a `User` is never compared with a customer that has the same key.

### Conditions on a list

`array_any()` and `array_all()` accept a list that does not depend on the entity. The condition is repeated for each element when the query runs:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Without element, `array_any()` is false and `array_all()` true, as in PHP.

## Consequences

- PHP compares two objects with `===` by identity, and the database by value. `==` on value objects and the primary key of an entity is what the query means.
- The keys of a JSON column are read with a function of the application ([ADR 0017](0017-database-functions-and-triggers.md)): `#[SqlFunction(expression: '{0} ->> {1}')]`.
- An empty PHP array is saved as `[]`, not `{}`.
- A value object spread over several columns, such as an amount and its currency, came with [ADR 0021](0021-properties-of-several-columns.md).
- PostgreSQL arrays, such as `TEXT[]`, are not supported: `JSONB` holds the same lists.
