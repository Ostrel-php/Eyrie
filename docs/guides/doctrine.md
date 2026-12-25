---
title: Coming from Doctrine
description: "Convert the entities of Doctrine to the ones of Eyrie with Rector, on the same tables."
---

To compare the two ORMs before choosing, read [Eyrie vs Doctrine](eyrie-vs-doctrine.md).

Eyrie works on the tables that Doctrine created. A rule for [Rector][rector], 2.9.3 or later, converts the entities mapped with attributes:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Keep `doctrine/orm` installed while it runs, and convert the entities that refer to each other at the same time. Then run your coding standard.

```diff
-#[ORM\Entity(repositoryClass: ArticleRepository::class)]
+#[Entity]
+#[ORM\Entity(repositoryClass: ArticleRepository::class)]
 class Article
 {
-    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
-    private ?int $id = null;
+    public private(set) int $id;

-    #[ORM\Column(length: 180, unique: true)]
-    private ?string $slug = null;
+    #[Column(type: 'VARCHAR(180)')]
+    #[Unique]
+    public private(set) string $slug;

-    #[ORM\ManyToOne(inversedBy: 'articles')]
-    #[ORM\JoinColumn(nullable: false)]
-    private ?User $author = null;
+    public private(set) User $author;

-    /** @var Collection<int, Comment> */
-    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'article')]
-    private Collection $comments;
+    /** @var list<Comment> */
+    #[ReferencedBy(Comment::class, 'article')]
+    public private(set) array $comments;

+    #[NotMapped]
     private ?string $preview = null;
 }
```

- **Columns:** they keep their names and their types. A column without an explicit `name` gets the name that Doctrine gives it with its `underscore` [naming strategy][naming], which the Symfony recipe of Doctrine sets: `createdAt` is stored in `created_at`, and the class `BlogPost` in the table `blog_post`. Eyrie names columns and tables in snake case by default too, so these names need no attribute. A `name` given to `ORM\Column` or `ORM\Table` is kept.
- **Visibility:** a closure reads the properties, so `private` becomes `public private(set)`. Only the class can still write them.
- **Null:** the type follows the column. A required property that started at `null` is now uninitialized until it has a value.
- **Collections:** they become arrays, also in the constructor. `#[ORM\OrderBy]` and `indexBy` become the [`orderBy:` and `indexBy:`](relations.md#ordered-and-indexed-collections) arguments of the relation.
- **Other properties:** Eyrie maps every property. The ones that Doctrine ignored have `#[NotMapped]`.

## What is left to do

What has no equivalent keeps its Doctrine attribute, with the arguments left to handle. Search for `ORM\`:

| Doctrine | With Eyrie |
|---|---|
| `cascade: ['persist']` | give every entity to [`insert()`](writes.md), which sorts them |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | the foreign keys of the database keep their `ON DELETE`; otherwise, delete the entities yourself |
| `fetch` | [`include()`](relations.md#loading-relations), in each query |
| `#[OrderBy]` by an association, `indexBy` by an association or a column that can be null | the collection is ordered by primary key: sort the array, or write a query |
| `repositoryClass` | a class of yours, which receives the `Database` |
| `#[PrePersist]` and the other callbacks | the constructor, or a [trigger](database.md) |
| an identifier generator | `Uuid::v7()` in the constructor |
| `simple_array` and your own types | an `array` stored as [JSON](types.md#json), or a [value object](types.md#value-objects) |
| inheritance (`#[InheritanceType]`) | no equivalent: these entities are not converted |

The methods that use a collection, such as `$this->comments->add($comment)`, are not changed: PHPStan reports them.

A column whose property has no type is not converted: run the `doctrineCodeQuality` set of Rector first, which adds the types.

## Connecting to the same database

Eyrie reads the same `DATABASE_URL` as Doctrine in Symfony. A URL written for Doctrine, such as `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, is accepted, but its query string is ignored: `serverVersion` only serves to recognize MariaDB, and `charset`, `sslmode` and the other options have no effect. See [Connection URLs](configuration.md#connection-urls).

## Checking the result

`eyrie:schema:check` compares the entities with the database ([migrations](migrations.md)). Two differences are normal:

- **An index with a condition** is created again: Eyrie recognizes it by its own name. Remove the previous one.
- **A sequence:** with DBAL 3, Doctrine read the identifiers from a sequence, and the column has no default value. Nothing reports it before the first `insert()`, which fails. Declare the sequence:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
