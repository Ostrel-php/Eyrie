# ADR 0023: Converting the entities of Doctrine

- **Status:** Accepted
- **Date:** 2026-12-16
- **Version:** 0.10.0

## Context

A project that tries Eyrie has entities of Doctrine, on tables that hold data. Writing the attributes again by hand is long, and a wrong name or type is only found later. Rector can do it: Eyrie already has a rule for it ([ADR 0020](0020-code-tools.md)).

## Decision

1. **The tables stay the same.** `DoctrineEntityRector` gives the names and types that Doctrine gave to the columns, when they are not the ones of Eyrie: `VARCHAR(180)`, `TIMESTAMP(0)`. The type matters for a date: a column without time zone holds a local time ([ADR 0016](0016-functions-dates-and-groups.md)).
2. **What has no equivalent stays,** with its Doctrine attribute and only the arguments left to handle: `#[ORM\ManyToOne(cascade: ['persist'])]`. Nothing disappears without a word, and a search for `ORM\` is the list of what is left to do. Comments or a report would be a second list to keep.
3. **The properties become readable,** `public private(set)`, as the closures read them. In a trait or a parent class, it is `public protected(set)`: the child class writes them when an entity is read.
4. **The type follows the column.** `private ?string $name = null` on a `NOT NULL` column is the usual way to say "not set yet" with Doctrine. Eyrie says it with an uninitialized property, and would propose to drop the `NOT NULL` of a `?string`. The parameters of a constructor keep their type, as its callers may give `null`.
5. **`#[NotMapped]`, a new attribute,** for a property without a column. Eyrie maps every property, and the ones that Doctrine ignored, such as a password before it is hashed, would become columns.
6. **Nothing is converted halfway:** a property with an unknown type, or an entity that uses inheritance, is left as it is.
7. **The methods are left to the developer.** `$this->comments->add()` has several translations, and PHPStan finds each of them once the property is an array.

## Consequences

- The test creates the tables with Doctrine itself, converts the entities, and compares them with the database as `eyrie:schema:check` does. Only three known differences remain: an index with a condition, a sequence, and a type that Eyrie does not have. It also reads and writes the converted entities, and checks that no row changes. Doctrine ORM is a development dependency for it.
- The test found two bugs, fixed in 0.9.1: a relation with a default value was erased by `update()`, and the default value of a `VARCHAR` was reported as different.
- The names without argument follow the `underscore` strategy of Doctrine. A project with another one gets wrong names, which `eyrie:schema:check` reports.
- An entity that has the attributes of both libraries cannot be used by Doctrine any more: the entities that refer to each other are converted at once.
