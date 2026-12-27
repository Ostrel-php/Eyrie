---
title: "FindsEntities"
description: "The finders of a repository: find(), findBy(), findOneBy() and the others."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

A trait for the repositories that come from Doctrine: their callers do not change.

## FindsEntities

```php
trait Eyrie\FindsEntities
```

The finders of the repositories of Doctrine, for a repository that no longer extends one of its classes. The class
declares its entity in the constant `ENTITY`, and has a `Eyrie\Database` in its property `$db`, or the class of a document
and a `Eyrie\Document\DocumentStore`:

    final class ArticleRepository
    {
        // @use FindsEntities<Article>, in a docblock, for the static analysis
        use FindsEntities;

        private const string ENTITY = Article::class;

        public function __construct(private readonly Database $db)
        {
        }
    }

The relations are not loaded when the code reads them: `$include` gives the ones to load, as in Query::include(). Each of
its elements is a closure, or the list of the closures of a path that goes through a collection.

### find()

```php
public function find(mixed $id, array $include = []): ?object
```

The entity that has a primary key, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$id` | `mixed` |  | the primary key, by property for a composite one |
| `$include` | `list<\Closure\|non-empty-list<\Closure>>` | `[]` | the relations to load |

**Returns** `T|null`

### findAll()

```php
public function findAll(array $include = []): array
```

All the entities.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$include` | `list<\Closure\|non-empty-list<\Closure>>` | `[]` | the relations to load |

**Returns** `list<T>`

### findBy()

```php
public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $include = []): array
```

The entities that have these values.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$criteria` | `array<string, mixed>` |  | values by property: a list for one of them, null for none |
| `$orderBy` | `array<string, string\|\SortDirection>\|null` | `null` | "ASC" or "DESC" by property |
| `$limit` | `int\|null` | `null` | the number of entities, null for all of them |
| `$offset` | `int\|null` | `null` | the number of entities to skip |
| `$include` | `list<\Closure\|non-empty-list<\Closure>>` | `[]` | the relations to load |

**Returns** `list<T>`

### findOneBy()

```php
public function findOneBy(array $criteria, ?array $orderBy = null, array $include = []): ?object
```

The first entity that has these values, null when there is none.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$criteria` | `array<string, mixed>` |  | values by property: a list for one of them, null for none |
| `$orderBy` | `array<string, string\|\SortDirection>\|null` | `null` | "ASC" or "DESC" by property |
| `$include` | `list<\Closure\|non-empty-list<\Closure>>` | `[]` | the relations to load |

**Returns** `T|null`

### count()

```php
public function count(array $criteria = []): int
```

The number of entities that have these values.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$criteria` | `array<string, mixed>` | `[]` | values by property: a list for one of them, null for none |
