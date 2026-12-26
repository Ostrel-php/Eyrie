# ADR 0035: Check constraints and comments in the migrations

- **Status:** Accepted
- **Date:** 2026-12-26
- **Version:** 1.1.0

## Context

The migrations are generated from the entities ([ADR 0015](0015-schema-management.md)). Two parts of a table have no attribute, and are written by hand in a migration, then forgotten when the entity changes:

- **A check constraint,** such as a price that cannot be negative: the last guard against raw SQL, another application, or a set-based `update()`, none of which run the validation of the framework.
- **A comment** on a table or a column, read by the people and the tools that open the database without the code.

PostgreSQL and MySQL rewrite the expression of a check when they store it: the text of the attribute cannot be compared with the one of the database. The indexes with options have the same problem, solved by a hash of the declared SQL at the end of their name.

## Decision

```php
#[Entity(table: 'products', comment: 'What the shop sells')]
#[Check('discount_price IS NULL OR discount_price < price')]
final class Product
{
    #[Check('price >= 0')]
    #[Column(comment: 'In cents, without tax')]
    public int $price;

    public ?int $discountPrice = null;
}
```

### Checks

1. **`#[Check]`** holds an SQL expression on the columns of the row, as `#[Generated]` does. It goes on a property or on the class, any number of times: the place changes nothing, it only reads better next to what it is about.
2. **The name** ends with a hash of the expression, which tells whether the database has it. It starts with the table and the expression, so that the error of the database tells which rule is broken. An expression has no SQL comment, as it is written on one line.
3. **A new check** is a real statement, with a note: it fails if a row breaks it. SQLite creates the table again, as for the other changes that it cannot make.
4. **A check that is no longer declared is dropped by a real statement,** when a generated migration created it, unlike an index, whose removal is a comment. Dropping it loses no data, and keeping it would refuse values that the entity now accepts. A changed expression is both. It is dropped before the columns change, as it may read one of them. A computed column whose expression changes is created again: its checks, its comment and its indexes are written again with it.
5. **The checks written by hand** are left alone, as before, and so are the ones on an ignored column. MariaDB keeps a check in the definition of its column, which is copied when the column changes.

### Comments

6. **`comment:`** on `#[Column]`, `#[ForeignKey]` and `#[Entity]`. An attribute of its own, `#[Comment]`, would clash with the entity `Comment` of many applications.
7. **The migrations write them,** and `eyrie:schema:check` does not report their absence: the entities work without them.
8. **A comment without `comment:`** is left as it is in the database: it may come from elsewhere. Removing one is written by hand.
9. **SQLite** has no comments: they are ignored.

### Not in this version

- Checks deduced from the types, such as the cases of an enum: a new case would need a migration before the code that writes it.

## Consequences

- An expression is written once for the four databases, or uses what they have in common.
- The Rector rule converts the option `comment` of `#[ORM\Column]`, `#[ORM\Table]` and `#[ORM\JoinColumn]`.
- `#[Check]` is for an entity: on a property of a value object, whose columns have a name for each use, it throws a `MappingException`.
- MySQL wants the names of the checks to be unique in the database. Two tables clash when they have the same check and either share the first 54 characters of their name, or one takes the previous name of the other: the migration fails with the error 3822, and the constraint is renamed by hand, with the end of its name kept.
- A check that calls a function of the directory of functions needs the function first: move its statement in the first migration, as for an index with a condition.
